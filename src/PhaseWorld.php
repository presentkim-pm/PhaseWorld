<?php

/**
 *  ____                           _   _  ___
 * |  _ \ _ __ ___  ___  ___ _ __ | |_| |/ (_)_ __ ___
 * | |_) | '__/ _ \/ __|/ _ \ '_ \| __| ' /| | '_ ` _ \
 * |  __/| | |  __/\__ \  __/ | | | |_| . \| | | | | | |
 * |_|   |_|  \___||___/\___|_| |_|\__|_|\_\_|_| |_| |_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author       PresentKim (debe3721@gmail.com)
 * @link         https://github.com/PresentKim
 * @license      https://www.gnu.org/licenses/lgpl-3.0 LGPL-3.0 License
 *
 *   (\ /)
 *  ( . .) ♥
 *  c(")(")
 *
 * @noinspection PhpUnused
 */

declare(strict_types=1);

namespace kim\present\phaseworld;

use kim\present\lib\command\completion\CompletionRegistry;
use kim\present\libmultilingual\traits\MultilingualPluginTrait;
use kim\present\phaseworld\camera\JoinFadeTracker;
use kim\present\phaseworld\command\PhaseWorldCommand;
use kim\present\phaseworld\config\PhaseWorldConfig;
use kim\present\phaseworld\data\TemplateData;
use kim\present\phaseworld\event\PhaseWorldInstanceCreateEvent;
use kim\present\phaseworld\task\AsyncDirectoryDeleteTask;
use kim\present\phaseworld\world\InstanceName;
use kim\present\phaseworld\world\PhaseProviderEntry;
use kim\present\phaseworld\world\PhaseWorldProvider;
use kim\present\utils\playsound\FeedbackPreferences;
use kim\present\utils\playsound\FirstUseHints;
use kim\present\utils\toast\ToastUtils;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use pocketmine\utils\SingletonTrait;
use pocketmine\utils\Utils;
use pocketmine\world\format\io\ChunkData;
use pocketmine\world\World;

final class PhaseWorld extends PluginBase{
    use MultilingualPluginTrait;
    use SingletonTrait;

    public const PHASE_INSTANCE_DIR = ".phase_instance/";

    /** @var array<string, TemplateData> template name => template data */
    private array $worldTemplates = [];

    /** @var array<string, string> world name (with the instance directory prefix) => template name */
    private array $instances = [];

    /** @var array<string, true> directory => true, the instance directories that are being deleted */
    private array $deleting = [];

    private ?PhaseWorldCommand $command = null;

    private PhaseWorldConfig $config;

    /** Whether the arrival in an instance is shown as a toast (the `toast` key of the config) */
    private bool $toast = false;

    protected function onLoad() : void{
        self::setInstance($this);
        $this->config = new PhaseWorldConfig();
    }

    protected function onEnable() : void{
        $this->saveDefaultConfig();
        $config = PhaseWorldConfig::fromConfig($this->getConfig(), $this->getLogger());
        $this->config = $config;
        $this->toast = $config->toast;
        if($this->toast){
            ToastUtils::register($this);
        }

        $this->getServer()->getWorldManager()->getProviderManager()
             ->addProvider(new PhaseProviderEntry($this), "phase");
        $this->getLogger()->debug("Registered 'phase' world provider.");

        // Setup template directory
        $templateDir = $this->getDataFolder() . "templates/";
        if(!is_dir($templateDir)){
            mkdir($templateDir, 0777, true);
        }

        // Delay loading to ensure all custom block plugins are loaded
        $this->getScheduler()->scheduleDelayedTask(new ClosureTask(
            function() use ($templateDir) : void{
                // Auto-load templates
                $this->loadTemplatesFromDirectory($templateDir);

                // Cleanup stale phase instances
                $this->cleanupStaleInstances();
            }
        ), 1);

        CompletionRegistry::getInstance()->activate($this);
        $joinFadeTracker = new JoinFadeTracker($this, $config->joinFadeMaxWait);
        $this->getServer()->getPluginManager()->registerEvents($joinFadeTracker, $this);
        $this->command = new PhaseWorldCommand($this, $joinFadeTracker);
        $this->getServer()->getCommandMap()->register($this->getName(), $this->command);
        FeedbackPreferences::registerCommand($this);
    }

    protected function onDisable() : void{
        // Instance worlds read their chunks from the templates, so they are unloaded before the templates are closed.
        // The plugin is already disabled here, so removeInstance() deletes their folders right away.
        $worldManager = $this->getServer()->getWorldManager();
        foreach($worldManager->getWorlds() as $world){
            if($world->getProvider() instanceof PhaseWorldProvider){
                try{
                    $worldManager->unloadWorld($world, true);
                }catch(\InvalidArgumentException $e){
                    $this->getLogger()->warning(
                        "Could not unload instance '{$world->getFolderName()}': {$e->getMessage()}"
                    );
                }
            }
        }

        foreach($this->worldTemplates as $template){
            $template->close();
        }
        $this->worldTemplates = [];
    }

    /**
     * Loads every world folder in the directory that is not loaded as a template yet.
     *
     * @return int The number of newly loaded templates
     */
    public function loadTemplatesFromDirectory(string $dir) : int{
        $files = scandir($dir);
        if($files === false){
            return 0;
        }

        $loaded = 0;
        foreach(array_diff($files, ['.', '..']) as $file){
            $path = $dir . $file;
            if(is_dir($path)){
                if(isset($this->worldTemplates[InstanceName::normalizeTemplate($file)])){
                    continue; // already loaded (e.g. on /phaseworld reload)
                }
                $this->getLogger()->info("Auto-loading template: $file");
                if($this->loadTemplate($file, $path)){
                    $this->getLogger()->info("Loaded template: $file");
                    ++$loaded;
                }else{
                    $this->getLogger()->warning("Failed to load template: $file");
                }
            }
        }
        return $loaded;
    }

    private function cleanupStaleInstances() : void{
        $phaseBaseDir = $this->getServer()->getDataPath() . "worlds/" . self::PHASE_INSTANCE_DIR;
        if(!is_dir($phaseBaseDir)){
            return;
        }

        $files = scandir($phaseBaseDir);
        if($files === false){
            return;
        }

        foreach(array_diff($files, ['.', '..']) as $file){
            if(!is_dir($phaseBaseDir . $file)){
                continue;
            }
            // Only the folders this plugin makes, a folder of anyone else in there is left alone
            if(!InstanceName::isGenerated($file)){
                $this->getLogger()->debug("Skipped '$file' in the instance directory: not an instance folder name");
                continue;
            }
            if(isset($this->instances[self::PHASE_INSTANCE_DIR . $file])){
                continue; // a live instance, e.g. one that was created before the delayed cleanup ran
            }
            $this->removeInstance($file);
        }
    }

    public function createInstance(string $templateName) : ?string{
        $templateName = InstanceName::normalizeTemplate($templateName);
        if($this->getTemplate($templateName) === null){
            return null; // checked before the instance directory is made, so nothing is left behind
        }

        $instanceId = InstanceName::generate($templateName);
        $worldName = self::PHASE_INSTANCE_DIR . $instanceId;
        $instancePath = $this->getServer()->getDataPath() . "worlds/" . $worldName;

        if(!is_dir(dirname($instancePath))){
            mkdir(dirname($instancePath), 0777, true);
        }

        if(!mkdir($instancePath)){
            return null;
        }

        if(!$this->getServer()->getWorldManager()->loadWorld($worldName)){
            $this->getServer()->getAsyncPool()->submitTask(new AsyncDirectoryDeleteTask($instancePath));
            return null;
        }

        $this->instances[$worldName] = $templateName;
        $this->command?->syncNames();

        $world = $this->getServer()->getWorldManager()->getWorldByName($worldName);
        // The instance is never written to the disk, so the autosave has nothing to do but to serialize the entities
        $world?->setAutoSave(false);
        if($world !== null){
            (new PhaseWorldInstanceCreateEvent($world, $templateName))->call();
        }

        return $worldName;
    }

    /**
     * Forgets the instance and deletes its directory, in the background while the plugin is enabled.
     *
     * @param string $instanceName The instance directory name (`template#id`); a world name with the
     *                             {@link PHASE_INSTANCE_DIR} prefix is accepted too.
     */
    public function removeInstance(string $instanceName) : void{
        $instanceName = basename($instanceName);
        unset($this->instances[self::PHASE_INSTANCE_DIR . $instanceName]);
        if($this->isEnabled()){
            $this->command?->syncNames();
        }

        $worldDir = $this->getServer()->getDataPath() . "worlds/" . self::PHASE_INSTANCE_DIR . $instanceName;
        if(!is_dir($worldDir)){
            return;
        }

        if(isset($this->deleting[$worldDir])){
            return; // already being deleted
        }

        if($this->isEnabled()){
            $this->deleting[$worldDir] = true;
            $this->getServer()->getAsyncPool()->submitTask(new AsyncDirectoryDeleteTask(
                $worldDir,
                function(array $failed) use ($worldDir, $instanceName) : void{
                    unset($this->deleting[$worldDir]);
                    $this->warnDeleteFailures($instanceName, $failed);
                }
            ));
        }else{
            // While the server is shutting down the async pool may not run the task anymore
            $this->warnDeleteFailures($instanceName, AsyncDirectoryDeleteTask::deleteDirectory($worldDir));
        }
    }

    /** @param list<string> $failed */
    private function warnDeleteFailures(string $instanceName, array $failed) : void{
        if(count($failed) === 0){
            return;
        }
        $this->getLogger()->warning(
            "Could not delete " . count($failed) . " file(s) of the instance '$instanceName', "
            . "delete the folder by hand: " . implode(", ", array_slice($failed, 0, 3)) . (count($failed) > 3 ? ", ..." : "")
        );
    }

    /**
     * Unloads the instance world, which moves the players in it to the default world and deletes the instance.
     *
     * @param string $instanceName The instance name (`template#id`); a world name with the
     *                             {@link PHASE_INSTANCE_DIR} prefix is accepted too.
     *
     * @return bool false if there is no such instance or a plugin cancelled the unload
     */
    public function closeInstance(string $instanceName) : bool{
        $world = $this->getInstanceWorld($instanceName);
        return $world !== null && $this->getServer()->getWorldManager()->unloadWorld($world);
    }

    /**
     * @param string $instanceName The instance name (`template#id`); a world name with the
     *                             {@link PHASE_INSTANCE_DIR} prefix is accepted too.
     */
    public function getInstanceWorld(string $instanceName) : ?World{
        $worldName = self::PHASE_INSTANCE_DIR . basename($instanceName);
        if(!isset($this->instances[$worldName])){
            return null;
        }
        return $this->getServer()->getWorldManager()->getWorldByName($worldName);
    }

    public function isToastEnabled() : bool{
        return $this->toast;
    }

    /** Shows the action bar hint only the first time the player sees it, in every plugin */
    public function showFirstUseHint(Player $player, string $id, string $messageKey) : void{
        try{
            if(!FirstUseHints::once($player, "phaseworld." . $id)){
                return;
            }
        }catch(\RuntimeException $e){
            $this->getLogger()->warning("Could not record the hint '$id': " . $e->getMessage());
            return;
        }
        $player->sendActionBarMessage($this->translate($messageKey, [], $player));
    }

    public function getTemplate(string $name) : ?TemplateData{
        return $this->worldTemplates[InstanceName::normalizeTemplate($name)] ?? null;
    }

    public function loadTemplate(string $name, string $path) : bool{
        $name = InstanceName::normalizeTemplate($name);
        if(!InstanceName::isValidTemplateName($name)){
            $this->getLogger()->warning(
                "Template folder '$name' is not loaded: a template name cannot be empty or contain '"
                . InstanceName::SEPARATOR . "', because an instance is named 'template" . InstanceName::SEPARATOR . "id'. Rename the folder."
            );
            return false;
        }
        if(isset($this->worldTemplates[$name])){
            return false;
        }

        $matching = $this->getServer()->getWorldManager()->getProviderManager()->getMatchingProviders($path);
        if(count($matching) === 0){
            $this->getLogger()->error("No suitable provider found for template path: $path");
            return false;
        }

        $entry = reset($matching);

        try{
            $provider = $entry->fromPath($path, $this->getLogger());
        }catch(\Throwable $e){
            $this->getLogger()->error("Failed to open template provider: " . $e->getMessage());
            return false;
        }

        $this->getLogger()->info("Opened template '$name' from '$path'. (Lazy Loading)");

        $this->worldTemplates[$name] = new TemplateData(
            $provider,
            clone $provider->getWorldData(),
            $provider->getWorldMinY(),
            $provider->getWorldMaxY(),
            $this->config->templateCacheMaxChunks
        );
        $this->command?->syncNames();

        return true;
    }

    public static function cloneChunkData(ChunkData $source) : ChunkData{
        return new ChunkData(
            Utils::cloneObjectArray($source->getSubChunks()),
            $source->isPopulated(),
            Utils::cloneObjectArray($source->getEntityNBT()),
            Utils::cloneObjectArray($source->getTileNBT())
        );
    }

    /** @return array<string, string> world name => template name */
    public function getInstances() : array{
        return $this->instances;
    }

    /** @return string[] The instance names (`template#id`), without the {@link PHASE_INSTANCE_DIR} prefix */
    public function getInstanceNames() : array{
        return array_map(basename(...), array_keys($this->instances));
    }

    /** @return array<string, TemplateData> template name => template data */
    public function getTemplates() : array{
        return $this->worldTemplates;
    }
}
