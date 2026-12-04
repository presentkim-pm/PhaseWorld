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
use kim\present\phaseworld\event\PhaseWorldInstancePreCreateEvent;
use kim\present\phaseworld\instance\InstanceCloseReason;
use kim\present\phaseworld\instance\InstanceCreateException;
use kim\present\phaseworld\instance\InstanceManager;
use kim\present\phaseworld\instance\PluginInstanceHost;
use kim\present\phaseworld\template\ReloadResult;
use kim\present\phaseworld\template\TemplateRegistry;
use kim\present\phaseworld\world\PhaseProviderEntry;
use kim\present\utils\playsound\FeedbackPreferences;
use kim\present\utils\playsound\FirstUseHints;
use kim\present\utils\toast\ToastUtils;
use pocketmine\event\EventPriority;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\player\Player;
use pocketmine\plugin\Plugin;
use pocketmine\plugin\PluginBase;
use pocketmine\resourcepacks\ResourcePackException;
use pocketmine\scheduler\ClosureTask;
use pocketmine\utils\SingletonTrait;
use pocketmine\world\format\io\ChunkData;
use pocketmine\world\World;

final class PhaseWorld extends PluginBase{
    use MultilingualPluginTrait;
    use SingletonTrait;

    public const PHASE_INSTANCE_DIR = ".phase_instance/";

    private PhaseWorldConfig $config;
    private TemplateRegistry $templates;
    private InstanceManager $instanceManager;

    private ?PhaseWorldCommand $command = null;

    /** @var (\Closure(World, string, InstanceCloseReason) : void)|null The hook that tells the players of a closing instance */
    private ?\Closure $ownCloseHook = null;

    protected function onLoad() : void{
        self::setInstance($this);

        // Read here and not in onEnable(), so that the API works as soon as the plugin is loaded
        $this->saveDefaultConfig();
        $this->config = PhaseWorldConfig::fromConfig($this->getConfig(), $this->getLogger());

        $syncNames = function() : void{
            $this->command?->syncNames();
        };
        $this->templates = new TemplateRegistry(
            $this->getLogger(),
            $this->getServer()->getWorldManager()->getProviderManager(),
            $this->config->templateCacheMaxChunks,
            $syncNames
        );
        $this->instanceManager = new InstanceManager(new PluginInstanceHost($this), $this->templates, $this->config);
        $this->instanceManager->setChangeListener($syncNames);
    }

    protected function onEnable() : void{
        // The provider comes first, so that a failure later on does not leave the plugin half enabled
        if(PhaseProviderEntry::register(
            $this->getServer()->getWorldManager()->getProviderManager(),
            $this->templates,
            $this->instanceManager
        )){
            $this->getLogger()->debug("Registered 'phase' world provider.");
        }

        // Setup template directory
        $templateDir = $this->getDataFolder() . "templates/";
        if(!is_dir($templateDir) && !@mkdir($templateDir, 0777, true) && !is_dir($templateDir)){
            $this->getLogger()->critical("Could not make the template directory '$templateDir', disabling the plugin");
            $this->getServer()->getPluginManager()->disablePlugin($this);
            return;
        }

        if($this->config->toast){
            try{
                ToastUtils::register($this);
            }catch(ResourcePackException $e){
                // The phar was built without the pack of toast-utils: the arrival is shown on the action bar instead
                $this->getLogger()->warning("Could not register the toast resource pack, toasts fall back to the action bar: " . $e->getMessage());
            }
        }

        // Delay loading to ensure all custom block plugins are loaded
        $this->getScheduler()->scheduleDelayedTask(new ClosureTask(
            function() use ($templateDir) : void{
                // Auto-load templates
                $this->templates->loadNew($templateDir);

                // Cleanup stale phase instances
                $this->instanceManager->cleanupStale();
            }
        ), 1);
        $this->instanceManager->start();
        $this->getLogger()->info($this->config->summarize());

        CompletionRegistry::getInstance()->activate($this);
        $joinFadeTracker = new JoinFadeTracker($this, $this->config->joinFadeMaxWait);
        $this->getServer()->getPluginManager()->registerEvents($joinFadeTracker, $this);
        $this->instanceManager->setJoiningCheck($joinFadeTracker->isJoining(...));
        $this->command = new PhaseWorldCommand($this, $joinFadeTracker);
        $this->getServer()->getPluginManager()->registerEvent(
            PlayerQuitEvent::class,
            $this->command->onPlayerQuit(...),
            EventPriority::MONITOR,
            $this
        );
        $this->getServer()->getCommandMap()->register($this->getName(), $this->command);
        // Without an owner: this plugin is disabled already while onDisable() closes the instances, and the players
        // in them are still told why they are moved
        $this->ownCloseHook = $this->command->onInstanceClosing(...);
        $this->addInstancePreCloseHook($this->ownCloseHook);
        if($this->config->playerFeedbackToggle){
            FeedbackPreferences::registerCommand($this);
        }
    }

    protected function onDisable() : void{
        // Instance worlds read their chunks from the templates, so they are unloaded before the templates are closed.
        // The plugin is already disabled here, so the instance folders are deleted right away.
        try{
            $this->instanceManager->closeAll(InstanceCloseReason::PLUGIN_DISABLE);
        }catch(\Throwable $e){
            $this->getLogger()->logException($e);
        }finally{
            $this->templates->closeAll();
            // The hook has no owner, so it is removed here, or enabling the plugin again would add a second one
            if($this->ownCloseHook !== null){
                $this->removeInstancePreCloseHook($this->ownCloseHook);
                $this->ownCloseHook = null;
            }
        }
    }

    /** The values of config.yml, with the wrong ones already replaced by the defaults */
    public function getPhaseConfig() : PhaseWorldConfig{
        return $this->config;
    }

    /**
     * Loads every world folder in the directory that is not loaded as a template yet.
     *
     * @return int The number of newly loaded templates
     */
    public function loadTemplatesFromDirectory(string $dir) : int{
        return $this->templates->loadNew($dir);
    }

    /**
     * Brings the templates in line with the `templates` folder: loads the new folders, opens the templates again that
     * have no open instances, and removes the ones whose folder is gone. Templates with open instances are kept as
     * they are until the instances are closed.
     *
     * @param bool $force Opens every template without open instances again, even if its files did not change
     */
    public function reloadTemplates(bool $force = false) : ReloadResult{
        return $this->templates->reload(
            $this->getDataFolder() . "templates/",
            $this->instanceManager->isTemplateInUse(...),
            $force
        );
    }

    /**
     * Creates an instance of the template and returns the name of its world, null if it could not be created.
     * The reason is only logged for debugging, {@link createInstanceOrThrow()} tells it.
     *
     * @return string|null The world name, with the {@link PHASE_INSTANCE_DIR} prefix
     */
    public function createInstance(string $templateName) : ?string{
        try{
            return $this->createInstanceOrThrow($templateName)->getFolderName();
        }catch(InstanceCreateException $e){
            $this->getLogger()->debug($e->getMessage());
            return null;
        }
    }

    /**
     * Creates an instance of the template. The template name is not case-sensitive. A handler of
     * {@link PhaseWorldInstancePreCreateEvent} that throws counts as cancelling it (logged, reason `cancelled`), one of
     * {@link PhaseWorldInstanceCreateEvent} that throws is only logged. Prefer this (or the world of
     * {@link getInstanceWorld()}) over {@link createInstance()}: the name format of the world name differs from the
     * instance name (`template#id`), and this one tells why it failed.
     *
     * @throws InstanceCreateException if it could not be created, {@link InstanceCreateException::getReason()} tells why
     *                                 (also while the plugin is not enabled)
     */
    public function createInstanceOrThrow(string $templateName) : World{
        return $this->instanceManager->create($templateName);
    }

    /**
     * Removes the instance. A loaded instance world is closed like {@link closeInstance()} does, which moves its
     * players away and deletes its folder: the folder is never deleted under an open world. Only the leftovers of an
     * instance that has no loaded world are forgotten and deleted, in the background while the plugin is enabled.
     * A name that is not the name of an instance this plugin made (`template#id`) is ignored.
     *
     * @param string $instanceName The instance directory name (`template#id`); a world name with the
     *                             {@link PHASE_INSTANCE_DIR} prefix is accepted too.
     *
     * @return bool false if the name is not an instance name, there was nothing to remove, or a plugin cancelled the unload
     */
    public function removeInstance(string $instanceName) : bool{
        return $this->instanceManager->discard($instanceName);
    }

    /**
     * Unloads the instance world and deletes the instance. The players who moved in with /phaseworld are moved back to
     * where they were by the hook of this plugin; PocketMine moves the others to the default world, unless a pre-close
     * hook of yours moved them first.
     *
     * @param string $instanceName The instance name (`template#id`); a world name with the
     *                             {@link PHASE_INSTANCE_DIR} prefix is accepted too.
     *
     * @return bool false if there is no such instance or a plugin cancelled the unload
     */
    public function closeInstance(string $instanceName, InstanceCloseReason $reason = InstanceCloseReason::API) : bool{
        return $this->instanceManager->close($instanceName, $reason);
    }

    /**
     * Adds a hook that runs when an instance is about to be unloaded, whoever unloads it: closeInstance(), the timer of
     * `empty-instance-timeout`, the disabling of the plugin or another plugin. It runs after the WorldUnloadEvent and
     * only if no plugin cancelled it, so the unload goes on after the hook, and the players are still in the world.
     * An unload that another plugin forces with `unloadWorld($world, true)` after cancelling the event runs no hook,
     * only the {@link PhaseWorldInstanceCloseEvent} is called then.
     *
     * The same closure object is added once. A hook that is given an owner is skipped and dropped once the owner is
     * disabled, so pass your plugin to not leave a dead hook behind. Add the hook in onEnable(): a dropped hook does not
     * come back when its owner is enabled again.
     *
     * @param \Closure(World, string, InstanceCloseReason) : void $hook The world, the instance name and why it closes
     * @param Plugin|null $owner The plugin that adds the hook
     *
     * @return bool false if the hook was added already
     */
    public function addInstancePreCloseHook(\Closure $hook, ?Plugin $owner = null) : bool{
        return $this->instanceManager->addPreCloseHook($hook, $owner);
    }

    /**
     * Removes a hook added with {@link addInstancePreCloseHook()}, e.g. when a plugin that added one is disabled
     *
     * @param \Closure(World, string, InstanceCloseReason) : void $hook The very same closure object that was added
     *
     * @return bool false if the hook was not added
     */
    public function removeInstancePreCloseHook(\Closure $hook) : bool{
        return $this->instanceManager->removePreCloseHook($hook);
    }

    /**
     * @param string $instanceName The instance name (`template#id`); a world name with the
     *                             {@link PHASE_INSTANCE_DIR} prefix is accepted too.
     */
    public function getInstanceWorld(string $instanceName) : ?World{
        return $this->instanceManager->getWorld($instanceName);
    }

    /**
     * Lets `empty-instance-timeout` close the instance once nobody is in it. /phaseworld create calls it, instances made
     * with the API are never closed by the timer.
     *
     * @internal
     */
    public function closeInstanceWhenEmpty(string $instanceName) : void{
        $this->instanceManager->closeWhenEmpty($instanceName);
    }

    /** The name (`template#id`) of the instance the world is, null if the world is not an instance */
    public function getInstanceName(World $world) : ?string{
        return $this->instanceManager->getNameOf($world);
    }

    public function isToastEnabled() : bool{
        return $this->config->toast;
    }

    /**
     * Shows the action bar hint only the first time the player sees it, in every plugin
     *
     * @internal
     * @param array<int, float|int|string> $params The parameters of the message
     */
    public function showFirstUseHint(Player $player, string $id, string $messageKey, array $params = []) : void{
        if(!$this->config->firstUseHint){
            return;
        }
        try{
            if(!FirstUseHints::once($player, "phaseworld." . $id)){
                return;
            }
        }catch(\RuntimeException $e){
            $this->getLogger()->warning("Could not record the hint '$id': " . $e->getMessage());
            return;
        }
        $player->sendActionBarMessage($this->translate($messageKey, $params, $player));
    }

    /**
     * @param string $name The template name, not case-sensitive
     *
     * @return TemplateData|null null if no template of the name is loaded
     */
    public function getTemplate(string $name) : ?TemplateData{
        return $this->templates->get($name);
    }

    /**
     * @param string $name The template name, not case-sensitive
     * @param string $path The world folder of the template
     *
     * @return bool false if the template could not be loaded: the name is not valid, a template of the name is loaded
     *              already, or no world provider can read the folder
     */
    public function loadTemplate(string $name, string $path) : bool{
        return $this->templates->load($name, $path);
    }

    /** @deprecated Use {@link TemplateData::cloneChunk()} */
    public static function cloneChunkData(ChunkData $source) : ChunkData{
        return TemplateData::cloneChunk($source);
    }

    /**
     * The open instances. Unlike {@link getInstanceNames()} the keys are world names, with the
     * {@link PHASE_INSTANCE_DIR} prefix, which is what {@link createInstance()} returns too.
     *
     * @return array<string, string> world name => template name
     */
    public function getInstances() : array{
        return $this->instanceManager->all();
    }

    /** @return string[] The instance names (`template#id`), without the {@link PHASE_INSTANCE_DIR} prefix */
    public function getInstanceNames() : array{
        return $this->instanceManager->getNames();
    }

    /**
     * The loaded templates. Do not close them, the plugin does that.
     *
     * @deprecated Use {@link getTemplateNames()} to list them and {@link getTemplate()} to get one
     *
     * @return array<int|string, TemplateData> template name => template data. A template folder with a numeric name
     *                                         gives an integer key, which is what PHP does with such array keys.
     */
    public function getTemplates() : array{
        return $this->templates->all();
    }

    /** @return list<string> The names of the loaded templates, in lowercase */
    public function getTemplateNames() : array{
        return array_map(strval(...), array_keys($this->templates->all()));
    }
}
