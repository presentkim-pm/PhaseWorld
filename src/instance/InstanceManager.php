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

namespace kim\present\phaseworld\instance;

use kim\present\configreader\ConfigReader;
use kim\present\phaseworld\config\PhaseWorldConfig;
use kim\present\phaseworld\event\PhaseWorldInstanceCloseEvent;
use kim\present\phaseworld\event\PhaseWorldInstanceCreateEvent;
use kim\present\phaseworld\event\PhaseWorldInstancePreCreateEvent;
use kim\present\phaseworld\PhaseWorld;
use kim\present\phaseworld\task\AsyncDirectoryDeleteTask;
use kim\present\phaseworld\template\TemplateRegistry;
use kim\present\phaseworld\world\InstanceName;
use kim\present\phaseworld\world\PhaseWorldProvider;
use pocketmine\event\EventPriority;
use pocketmine\event\world\WorldUnloadEvent;
use pocketmine\scheduler\ClosureTask;
use pocketmine\world\World;

/** The open instances: creating, closing, deleting their folders, the limit and the timer for empty ones */
final class InstanceManager{
    /** Ticks between the checks for empty instances */
    private const EMPTY_CHECK_INTERVAL = 20;

    /** @var array<string, string> world name (with the instance directory prefix) => template name */
    private array $instances = [];

    /** @var array<string, true> directory => true, the instance directories that are being deleted */
    private array $deleting = [];

    private EmptyTracker $emptyTracker;

    /** @var array<string, InstanceCloseReason> world name => why the instance is being closed by this plugin */
    private array $closeReasons = [];

    /** Whether the worlds are unloaded by force, which goes on even if a plugin cancelled the unload */
    private bool $forcing = false;

    /** @var list<\Closure(World, string, InstanceCloseReason) : void> */
    private array $preCloseHooks = [];

    /** @var \Closure() : void|null */
    private ?\Closure $onChanged = null;

    public function __construct(
        private readonly PhaseWorld $plugin,
        private readonly TemplateRegistry $templates,
        private readonly PhaseWorldConfig $config
    ){
        $this->emptyTracker = new EmptyTracker(ConfigReader::secondsToTicks($config->emptyInstanceTimeout));
    }

    /** @param \Closure() : void|null $onChanged Called when an instance is added or removed */
    public function setChangeListener(?\Closure $onChanged) : void{
        $this->onChanged = $onChanged;
    }

    /**
     * Adds a hook that runs when an instance is about to be unloaded, whoever unloads it: closeInstance(), the empty
     * instance timer, the disabling of the plugin or another plugin. It runs after the WorldUnloadEvent was called
     * and only if no plugin cancelled it, right before the players are moved out of the world, so it is the place to
     * tell them and move them away. A hook that throws is logged and skipped.
     *
     * @param \Closure(World, string, InstanceCloseReason) : void $hook The world, the instance name and why it closes
     */
    public function addPreCloseHook(\Closure $hook) : void{
        $this->preCloseHooks[] = $hook;
    }

    /** Starts the timer that closes the empty instances, if `empty-instance-timeout` is on */
    public function start() : void{
        $this->plugin->getServer()->getPluginManager()->registerEvent(
            WorldUnloadEvent::class,
            $this->onWorldUnload(...),
            EventPriority::MONITOR,
            $this->plugin,
            true
        );
        if($this->config->emptyInstanceTimeout <= 0.0){
            return;
        }
        $this->plugin->getScheduler()->scheduleRepeatingTask(
            new ClosureTask($this->closeEmptyInstances(...)),
            self::EMPTY_CHECK_INTERVAL
        );
    }

    /**
     * @return World The world of the new instance
     * @throws InstanceCreateException if the instance could not be created
     */
    public function create(string $templateName) : World{
        $templateName = InstanceName::normalizeTemplate($templateName);
        if($this->templates->get($templateName) === null){
            throw InstanceCreateException::of(InstanceCreateException::TEMPLATE_NOT_FOUND, $templateName);
        }
        if($this->config->maxInstances > 0 && count($this->instances) >= $this->config->maxInstances){
            throw InstanceCreateException::of(
                InstanceCreateException::LIMIT_REACHED,
                $templateName,
                "max-instances is {$this->config->maxInstances}"
            );
        }

        try{
            $instanceName = InstanceName::generate($templateName);
        }catch(\Exception $e){
            throw InstanceCreateException::of(InstanceCreateException::DIRECTORY_FAILED, $templateName, $e->getMessage(), $e);
        }

        $event = new PhaseWorldInstancePreCreateEvent($templateName, $instanceName);
        $event->call();
        if($event->isCancelled()){
            throw InstanceCreateException::of(InstanceCreateException::CANCELLED, $templateName);
        }

        $server = $this->plugin->getServer();
        $worldName = PhaseWorld::PHASE_INSTANCE_DIR . $instanceName;
        $instancePath = $server->getDataPath() . "worlds/" . $worldName;

        $parent = dirname($instancePath);
        if(!is_dir($parent) && !@mkdir($parent, 0777, true) && !is_dir($parent)){
            throw InstanceCreateException::of(InstanceCreateException::DIRECTORY_FAILED, $templateName, $parent);
        }
        if(!@mkdir($instancePath)){
            throw InstanceCreateException::of(InstanceCreateException::DIRECTORY_FAILED, $templateName, $instancePath);
        }

        $worldManager = $server->getWorldManager();
        try{
            $loaded = $worldManager->loadWorld($worldName);
        }catch(\Throwable $e){
            $this->forget($worldName);
            $this->deleteDirectory($instanceName, $instancePath);
            throw InstanceCreateException::of(InstanceCreateException::LOAD_FAILED, $templateName, $e->getMessage(), $e);
        }
        $world = $loaded ? $worldManager->getWorldByName($worldName) : null;
        if($world === null){
            $this->forget($worldName);
            $this->deleteDirectory($instanceName, $instancePath);
            throw InstanceCreateException::of(InstanceCreateException::LOAD_FAILED, $templateName);
        }

        // An instance is never written to the disk, so the autosave would only serialize the entities for nothing
        $world->setAutoSave(false);
        // The provider registered the instance when the world was loaded, this is for the case it did not
        $this->register($instanceName, $templateName);

        (new PhaseWorldInstanceCreateEvent($world, $templateName))->call();
        return $world;
    }

    /**
     * Registers the instance, which the provider does as soon as it is made: so an instance is known even when another
     * plugin loaded it with WorldManager::loadWorld() instead of createInstance(). Nothing happens if it is known.
     */
    public function register(string $instanceName, string $templateName) : void{
        $worldName = PhaseWorld::PHASE_INSTANCE_DIR . basename($instanceName);
        if(isset($this->instances[$worldName])){
            return;
        }
        $this->instances[$worldName] = $templateName;
        $this->emptyTracker->begin($worldName, $this->plugin->getServer()->getTick());
        $this->changed();
    }

    /**
     * Forgets the instance and deletes its directory, in the background while the plugin is enabled. This is what
     * the provider calls when the world is unloaded.
     */
    public function remove(string $instanceName) : void{
        $instanceName = basename($instanceName);
        $worldName = PhaseWorld::PHASE_INSTANCE_DIR . $instanceName;
        $templateName = $this->instances[$worldName] ?? null;
        $reason = $this->closeReasons[$worldName] ?? InstanceCloseReason::EXTERNAL;
        $this->forget($worldName);

        if($templateName !== null){
            if($this->plugin->isEnabled()){
                $this->changed();
            }
            try{
                (new PhaseWorldInstanceCloseEvent($instanceName, $templateName, $reason))->call();
            }catch(\Throwable $e){
                $this->plugin->getLogger()->logException($e);
            }
        }

        $worldDir = $this->plugin->getServer()->getDataPath() . "worlds/" . $worldName;
        if(is_dir($worldDir)){
            $this->deleteDirectory($instanceName, $worldDir);
        }
    }

    /**
     * Unloads the instance world, which moves the players in it to the default world and deletes the instance.
     *
     * @return bool false if there is no such instance or a plugin cancelled the unload
     */
    public function close(string $instanceName, InstanceCloseReason $reason = InstanceCloseReason::API) : bool{
        $world = $this->getWorld($instanceName);
        if($world === null){
            return false;
        }

        $worldName = $world->getFolderName();
        $this->closeReasons[$worldName] = $reason;
        try{
            return $this->plugin->getServer()->getWorldManager()->unloadWorld($world);
        }finally{
            unset($this->closeReasons[$worldName]);
        }
    }

    /** Unloads every instance world, which moves the players in them away and deletes the instances */
    public function closeAll(InstanceCloseReason $reason) : void{
        $worldManager = $this->plugin->getServer()->getWorldManager();
        $this->forcing = true;
        try{
            foreach($worldManager->getWorlds() as $world){
                if(!$world->getProvider() instanceof PhaseWorldProvider){
                    continue;
                }
                $this->closeReasons[$world->getFolderName()] = $reason;
                try{
                    $worldManager->unloadWorld($world, true);
                }catch(\Throwable $e){
                    $this->plugin->getLogger()->warning(
                        "Could not unload instance '{$world->getFolderName()}': {$e->getMessage()}"
                    );
                }finally{
                    unset($this->closeReasons[$world->getFolderName()]);
                }
            }
        }finally{
            $this->forcing = false;
        }
    }

    /** Deletes the instance folders that an earlier run left behind, a folder that is not an instance is left alone */
    public function cleanupStale() : void{
        $phaseBaseDir = $this->plugin->getServer()->getDataPath() . "worlds/" . PhaseWorld::PHASE_INSTANCE_DIR;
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
                $this->plugin->getLogger()->debug("Skipped '$file' in the instance directory: not an instance folder name");
                continue;
            }
            if(isset($this->instances[PhaseWorld::PHASE_INSTANCE_DIR . $file])){
                continue; // a live instance, e.g. one that was created before the delayed cleanup ran
            }
            $this->remove($file);
        }
    }

    /**
     * @param string $instanceName The instance name (`template#id`); a world name with the
     *                             {@link PhaseWorld::PHASE_INSTANCE_DIR} prefix is accepted too.
     */
    public function getWorld(string $instanceName) : ?World{
        $worldName = PhaseWorld::PHASE_INSTANCE_DIR . basename($instanceName);
        if(!isset($this->instances[$worldName])){
            return null;
        }
        return $this->plugin->getServer()->getWorldManager()->getWorldByName($worldName);
    }

    /** The name (`template#id`) of the instance the world is, null if the world is not an instance */
    public function getNameOf(World $world) : ?string{
        return $this->getWorld($world->getFolderName()) === $world ? basename($world->getFolderName()) : null;
    }

    /** @return array<string, string> world name (with the instance directory prefix) => template name */
    public function all() : array{
        return $this->instances;
    }

    /** @return list<string> The instance names (`template#id`) */
    public function getNames() : array{
        return array_values(array_map(basename(...), array_keys($this->instances)));
    }

    public function count() : int{
        return count($this->instances);
    }

    /** Whether an instance of the template (lowercase name) is open */
    public function isTemplateInUse(string $templateName) : bool{
        return in_array($templateName, $this->instances, true);
    }

    /** Runs the pre-close hooks of an instance that is going to be unloaded, if the unload was not cancelled */
    private function onWorldUnload(WorldUnloadEvent $event) : void{
        if($event->isCancelled() && !$this->forcing){
            return;
        }
        $world = $event->getWorld();
        $worldName = $world->getFolderName();
        if(!isset($this->instances[$worldName]) || !$world->getProvider() instanceof PhaseWorldProvider){
            return;
        }
        $this->runPreCloseHooks($world, $this->closeReasons[$worldName] ?? InstanceCloseReason::EXTERNAL);
    }

    private function runPreCloseHooks(World $world, InstanceCloseReason $reason) : void{
        $instanceName = basename($world->getFolderName());
        foreach($this->preCloseHooks as $hook){
            try{
                $hook($world, $instanceName, $reason);
            }catch(\Throwable $e){
                $this->plugin->getLogger()->logException($e);
            }
        }
    }

    private function closeEmptyInstances() : void{
        $server = $this->plugin->getServer();
        $now = $server->getTick();

        foreach(array_keys($this->instances) as $worldName){
            $world = $server->getWorldManager()->getWorldByName($worldName);
            if($world === null){
                continue;
            }
            if(!$this->emptyTracker->isExpired($worldName, count($world->getPlayers()) === 0, $now)){
                continue;
            }

            $instanceName = basename($worldName);
            $this->plugin->getLogger()->info("Closing the instance '$instanceName': no players for {$this->config->emptyInstanceTimeout} seconds");
            try{
                $this->close($instanceName, InstanceCloseReason::EMPTY_TIMEOUT);
            }catch(\Throwable $e){
                $this->plugin->getLogger()->logException($e);
            }
            // A closed instance is forgotten by now, so this only waits for the next timeout when a plugin cancelled it
            $this->emptyTracker->restart($worldName, $now);
        }
    }

    /** Deletes the directory unless it is being deleted already, and tells when something could not be deleted */
    private function deleteDirectory(string $instanceName, string $worldDir) : void{
        if(isset($this->deleting[$worldDir])){
            return;
        }

        // An instance that was never written has an empty folder, which is not worth a task
        $entries = is_dir($worldDir) ? @scandir($worldDir) : false;
        if($entries !== false && count($entries) <= 2){
            if(!@rmdir($worldDir)){
                $this->warnDeleteFailures($instanceName, [$worldDir]);
            }
            return;
        }

        if($this->plugin->isEnabled()){
            $this->deleting[$worldDir] = true;
            $this->plugin->getServer()->getAsyncPool()->submitTask(new AsyncDirectoryDeleteTask(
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
        $this->plugin->getLogger()->warning(
            "Could not delete " . count($failed) . " file(s) of the instance '$instanceName', "
            . "delete the folder by hand: " . implode(", ", array_slice($failed, 0, 3)) . (count($failed) > 3 ? ", ..." : "")
        );
    }

    private function forget(string $worldName) : void{
        unset($this->instances[$worldName], $this->closeReasons[$worldName]);
        $this->emptyTracker->forget($worldName);
    }

    private function changed() : void{
        if($this->onChanged !== null){
            ($this->onChanged)();
        }
    }
}
