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
use kim\present\phaseworld\template\TemplateRegistry;
use kim\present\phaseworld\world\InstanceName;
use kim\present\phaseworld\world\PhaseWorldProvider;
use pocketmine\event\world\WorldLoadEvent;
use pocketmine\event\world\WorldUnloadEvent;
use pocketmine\plugin\Plugin;
use pocketmine\world\World;

/** The open instances: creating, closing, deleting their folders, the limit and the timer for empty ones */
final class InstanceManager{
    /** Ticks between the checks for empty instances */
    private const EMPTY_CHECK_INTERVAL = 20;

    /** @var array<string, string> world name (with the instance directory prefix) => template name */
    private array $instances = [];

    /** Null when `empty-instance-timeout` is off, so nothing is counted for nothing */
    private ?EmptyTracker $emptyTracker = null;

    /** @var array<string, true> world name => the instances that are closed when empty, the ones /phaseworld made */
    private array $closedWhenEmpty = [];

    private InstanceDirectoryRemover $remover;

    /** @var array<string, InstanceCloseReason> world name => why the instance is being closed by this plugin */
    private array $closeReasons = [];

    /** Whether the worlds are unloaded by force, which goes on even if a plugin cancelled the unload */
    private bool $forcing = false;

    /** @var list<array{\Closure(World, string, InstanceCloseReason) : void, Plugin|null}> hook and its owner */
    private array $preCloseHooks = [];

    /** @var \Closure() : void|null */
    private ?\Closure $onChanged = null;

    /** @var \Closure(string) : bool|null Whether a player is on the way to the world (by world name) */
    private ?\Closure $isJoining = null;

    public function __construct(
        private readonly InstanceHost $host,
        private readonly TemplateRegistry $templates,
        private readonly PhaseWorldConfig $config
    ){
        if($config->emptyInstanceTimeout > 0.0){
            $this->emptyTracker = new EmptyTracker(ConfigReader::secondsToTicks($config->emptyInstanceTimeout));
        }
        $this->remover = new InstanceDirectoryRemover($host);
    }

    /**
     * @param \Closure(string) : bool|null $isJoining Tells whether a player is on the way to the world (by world name):
     *                                                an instance that someone is moving into is not empty
     */
    public function setJoiningCheck(?\Closure $isJoining) : void{
        $this->isJoining = $isJoining;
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
     * A world that another plugin unloads by force (`unloadWorld($world, true)`) while a plugin cancelled the event
     * runs no hook, nobody can tell it from a cancelled unload: only the {@link PhaseWorldInstanceCloseEvent} is called
     * when the instance is deleted.
     *
     * The same closure object is added once, adding it again is ignored. A hook with an owner is skipped and dropped
     * once the owner is disabled, so a plugin that forgets to remove its hook does not leave a dead one behind. Add the
     * hook in onEnable(): a dropped hook does not come back when its owner is enabled again.
     *
     * @param \Closure(World, string, InstanceCloseReason) : void $hook The world, the instance name and why it closes
     * @param Plugin|null $owner The plugin that adds the hook
     *
     * @return bool false if the hook was added already
     */
    public function addPreCloseHook(\Closure $hook, ?Plugin $owner = null) : bool{
        foreach($this->preCloseHooks as [$added]){
            if($added === $hook){
                return false;
            }
        }
        $this->preCloseHooks[] = [$hook, $owner];
        return true;
    }

    /**
     * Removes a hook added with {@link addPreCloseHook()}. Only who holds the closure object can remove it.
     *
     * @param \Closure(World, string, InstanceCloseReason) : void $hook The very same closure object that was added
     *
     * @return bool false if the hook was not added
     */
    public function removePreCloseHook(\Closure $hook) : bool{
        $remaining = [];
        foreach($this->preCloseHooks as $entry){
            if($entry[0] !== $hook){
                $remaining[] = $entry;
            }
        }
        $removed = count($remaining) !== count($this->preCloseHooks);
        $this->preCloseHooks = $remaining;
        return $removed;
    }

    /** Starts listening to the worlds that load and unload, and the timer that closes the empty instances */
    public function start() : void{
        $this->host->listen(WorldLoadEvent::class, $this->onWorldLoad(...));
        $this->host->listen(WorldUnloadEvent::class, $this->onWorldUnload(...));
        if($this->emptyTracker === null){
            return;
        }
        $this->host->scheduleRepeating($this->closeEmptyInstances(...), self::EMPTY_CHECK_INTERVAL);
    }

    /**
     * @return World The world of the new instance
     * @throws InstanceCreateException if the instance could not be created
     */
    public function create(string $templateName) : World{
        $templateName = InstanceName::normalizeTemplate($templateName);
        if(!$this->host->isEnabled()){
            // The phase provider is registered on enable, and the worlds are gone on disable
            throw InstanceCreateException::of(InstanceCreateException::LOAD_FAILED, $templateName, "the plugin is not enabled");
        }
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

        // A handler that throws cancels the creation: nothing is made yet, and the caller gets a reason, not the exception
        $event = new PhaseWorldInstancePreCreateEvent($templateName, $instanceName);
        try{
            $event->call();
        }catch(\Throwable $e){
            $this->host->getLogger()->logException($e);
            throw InstanceCreateException::of(InstanceCreateException::CANCELLED, $templateName, "an event handler threw: " . $e->getMessage(), $e);
        }
        if($event->isCancelled()){
            throw InstanceCreateException::of(InstanceCreateException::CANCELLED, $templateName);
        }

        $worldName = PhaseWorld::PHASE_INSTANCE_DIR . $instanceName;
        $instancePath = $this->host->getWorldsPath() . $worldName;

        $parent = dirname($instancePath);
        if(!is_dir($parent) && !@mkdir($parent, 0777, true) && !is_dir($parent)){
            throw InstanceCreateException::of(InstanceCreateException::DIRECTORY_FAILED, $templateName, $parent);
        }
        if(!@mkdir($instancePath)){
            throw InstanceCreateException::of(InstanceCreateException::DIRECTORY_FAILED, $templateName, $instancePath);
        }

        try{
            $loaded = $this->host->loadWorld($worldName);
        }catch(\Throwable $e){
            $this->forget($worldName);
            $this->remover->delete($instanceName, $instancePath);
            throw InstanceCreateException::of(InstanceCreateException::LOAD_FAILED, $templateName, $e->getMessage(), $e);
        }
        $world = $loaded ? $this->host->getWorldByName($worldName) : null;
        if($world === null){
            $this->forget($worldName);
            $this->remover->delete($instanceName, $instancePath);
            throw InstanceCreateException::of(InstanceCreateException::LOAD_FAILED, $templateName);
        }

        // An instance is never written to the disk, so the autosave would only serialize the entities for nothing
        $world->setAutoSave(false);
        // The world load event registered the instance already, this is for the case it did not
        $this->register($instanceName, $templateName);

        // The instance exists by now, so a handler that throws is logged and the creation still succeeds
        try{
            (new PhaseWorldInstanceCreateEvent($world, $templateName))->call();
        }catch(\Throwable $e){
            $this->host->getLogger()->logException($e);
        }
        return $world;
    }

    /**
     * Registers the instance, which the manager does when the world is loaded: so an instance is known even when another
     * plugin loaded it with WorldManager::loadWorld() instead of createInstance(). Nothing happens if it is known.
     */
    public function register(string $instanceName, string $templateName) : void{
        $worldName = PhaseWorld::PHASE_INSTANCE_DIR . basename($instanceName);
        if(isset($this->instances[$worldName])){
            return;
        }
        $this->instances[$worldName] = InstanceName::normalizeTemplate($templateName);
        $this->changed();
    }

    /**
     * Lets the timer of `empty-instance-timeout` close the instance once nobody is in it. Only the instances that
     * /phaseworld made are given to it: the ones other plugins make are theirs to close. The count starts now.
     */
    public function closeWhenEmpty(string $instanceName) : void{
        $worldName = PhaseWorld::PHASE_INSTANCE_DIR . basename($instanceName);
        if($this->emptyTracker === null || !isset($this->instances[$worldName])){
            return;
        }
        $this->closedWhenEmpty[$worldName] = true;
        $this->emptyTracker->begin($worldName, $this->host->getTick());
    }

    /**
     * Forgets the instance and deletes its directory, in the background while the plugin is enabled. This is what
     * the provider calls when the world is unloaded, so it never unloads a world itself ({@link discard()} does).
     */
    public function remove(string $instanceName) : void{
        $instanceName = basename($instanceName);
        $worldName = PhaseWorld::PHASE_INSTANCE_DIR . $instanceName;
        $templateName = $this->instances[$worldName] ?? null;
        $reason = $this->closeReasons[$worldName] ?? InstanceCloseReason::EXTERNAL;
        $this->forget($worldName);

        if($templateName !== null){
            try{
                (new PhaseWorldInstanceCloseEvent($instanceName, $templateName, $reason))->call();
            }catch(\Throwable $e){
                $this->host->getLogger()->logException($e);
            }
        }

        // The folder is never deleted under a world that is still loaded: its provider closing removes it later
        if($this->host->getWorldByName($worldName) !== null){
            return;
        }
        $worldDir = $this->host->getWorldsPath() . $worldName;
        if(is_dir($worldDir)){
            $this->remover->delete($instanceName, $worldDir);
        }
    }

    /**
     * Removes an instance for the API. An instance whose world is loaded is closed (unloaded), which deletes it: its
     * folder is never deleted under a world that is still open. Only the leftovers of an instance that has no loaded
     * world are forgotten and deleted. A name that is not one of an instance this plugin makes is ignored.
     *
     * @return bool false if the name is not an instance name, nothing was there to remove, or a plugin cancelled the unload
     */
    public function discard(string $instanceName) : bool{
        $instanceName = basename($instanceName);
        if(!InstanceName::isGenerated($instanceName)){
            return false;
        }
        if($this->getWorld($instanceName) !== null){
            return $this->close($instanceName);
        }

        $worldName = PhaseWorld::PHASE_INSTANCE_DIR . $instanceName;
        $found = isset($this->instances[$worldName]) || is_dir($this->host->getWorldsPath() . $worldName);
        $this->remove($instanceName);
        return $found;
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
            return $this->host->unloadWorld($world, false);
        }finally{
            unset($this->closeReasons[$worldName]);
        }
    }

    /** Unloads every instance world, which moves the players in them away and deletes the instances */
    public function closeAll(InstanceCloseReason $reason) : void{
        $this->forcing = true;
        try{
            foreach($this->host->getLoadedWorlds() as $world){
                if($this->getNameOf($world) === null){
                    continue;
                }
                $this->closeReasons[$world->getFolderName()] = $reason;
                try{
                    $this->host->unloadWorld($world, true);
                }catch(\Throwable $e){
                    // The unload broke half way: the instance is not kept as a registered one that has no way to close
                    $this->host->getLogger()->warning(
                        "Could not unload instance '{$world->getFolderName()}': {$e->getMessage()}"
                    );
                    $this->remove(basename($world->getFolderName()));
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
        $phaseBaseDir = $this->host->getWorldsPath() . PhaseWorld::PHASE_INSTANCE_DIR;
        if(!is_dir($phaseBaseDir)){
            return;
        }

        $files = scandir($phaseBaseDir);
        if($files === false){
            return;
        }

        $skipped = 0;
        $stale = [];
        foreach(array_diff($files, ['.', '..']) as $file){
            if(!is_dir($phaseBaseDir . $file)){
                continue;
            }
            // Only the folders this plugin makes, a folder of anyone else in there is left alone
            if(!InstanceName::isGenerated($file)){
                $this->host->getLogger()->debug("Skipped '$file' in the instance directory: not an instance folder name");
                ++$skipped;
                continue;
            }
            if(isset($this->instances[PhaseWorld::PHASE_INSTANCE_DIR . $file])){
                continue; // a live instance, e.g. one that was created before the delayed cleanup ran
            }
            $stale[$file] = $phaseBaseDir . $file;
        }
        // One background task for all the folders that have files
        $this->remover->deleteAll($stale);
        if($skipped > 0){
            $this->host->getLogger()->info(
                "Left $skipped folder(s) in '" . PhaseWorld::PHASE_INSTANCE_DIR . "' alone: their names are not instance names"
            );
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
        return $this->host->getWorldByName($worldName);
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

    /**
     * Registers the instance of a world that was loaded with the phase provider. This is done on the load event and not
     * when the provider is made: WorldManager::loadWorld() can fail after it made the provider (e.g. the generator is
     * missing) and then never closes it, which would leave an instance behind that has no world. It would take a slot
     * of max-instances for good, and keep its template in use. A world that did load always fires this event.
     */
    private function onWorldLoad(WorldLoadEvent $event) : void{
        $provider = $event->getWorld()->getProvider();
        if(!$provider instanceof PhaseWorldProvider){
            return;
        }
        $templateName = InstanceName::getTemplateName($provider->getPath());
        if($templateName !== null){
            $this->register(basename($provider->getPath()), $templateName);
        }
    }

    private function onWorldUnload(WorldUnloadEvent $event) : void{
        $world = $event->getWorld();
        $this->handleUnload($world, $event->isCancelled(), $world->getProvider() instanceof PhaseWorldProvider);
    }

    /**
     * Runs the pre-close hooks of an instance that is going to be unloaded. A cancelled unload runs nothing, except
     * while the worlds are unloaded by force: that goes on even if a plugin cancelled the event. A plugin that unloads
     * a world by force on its own and cancels the event nobody can tell apart, so the hooks do not run for it.
     *
     * @internal
     * @param bool $phaseProvider Whether the world is read by the phase provider
     */
    public function handleUnload(World $world, bool $cancelled, bool $phaseProvider) : void{
        if($cancelled && !$this->forcing){
            return;
        }
        $worldName = $world->getFolderName();
        if(!isset($this->instances[$worldName]) || !$phaseProvider){
            return;
        }
        $this->runPreCloseHooks($world, $this->closeReasons[$worldName] ?? InstanceCloseReason::EXTERNAL);
    }

    private function runPreCloseHooks(World $world, InstanceCloseReason $reason) : void{
        $instanceName = basename($world->getFolderName());
        $active = [];
        foreach($this->preCloseHooks as $entry){
            [$hook, $owner] = $entry;
            if($owner !== null && !$owner->isEnabled()){
                continue; // dropped: its owner is disabled
            }
            $active[] = $entry;
        }
        $this->preCloseHooks = $active;
        foreach($active as [$hook]){
            try{
                $hook($world, $instanceName, $reason);
            }catch(\Throwable $e){
                $this->host->getLogger()->logException($e);
            }
        }
    }

    private function closeEmptyInstances() : void{
        $tracker = $this->emptyTracker;
        if($tracker === null){
            return;
        }
        $now = $this->host->getTick();

        // Looking every instance up by name would walk the loaded worlds each time
        $loaded = [];
        foreach($this->host->getLoadedWorlds() as $world){
            $loaded[$world->getFolderName()] = $world;
        }

        foreach(array_keys($this->instances) as $worldName){
            $world = $loaded[$worldName] ?? null;
            if($world === null){
                // Registered but not loaded: it can never close, and it would take a slot of max-instances for good
                $this->host->getLogger()->warning("Forgetting the instance '" . basename($worldName) . "': its world is not loaded");
                $this->remove(basename($worldName)); // its folder is a leftover now
                continue;
            }
            if(!isset($this->closedWhenEmpty[$worldName])){
                continue;
            }
            // A player on the way in (the join fade is still running) does not count as nobody
            $empty = count($world->getPlayers()) === 0 && !($this->isJoining !== null && ($this->isJoining)($worldName));
            if(!$tracker->isExpired($worldName, $empty, $now)){
                continue;
            }

            $instanceName = basename($worldName);
            $this->host->getLogger()->info("Closing the instance '$instanceName': no players for {$this->config->emptyInstanceTimeout} seconds");
            try{
                $this->close($instanceName, InstanceCloseReason::EMPTY_TIMEOUT);
            }catch(\Throwable $e){
                $this->host->getLogger()->logException($e);
            }
            // A closed instance is forgotten by now, so this only waits for the next timeout when a plugin cancelled it
            $tracker->restart($worldName, $now);
        }
    }

    /** Forgets the instance and tells the listeners if there was one */
    private function forget(string $worldName) : void{
        $known = isset($this->instances[$worldName]);
        unset($this->instances[$worldName], $this->closeReasons[$worldName], $this->closedWhenEmpty[$worldName]);
        $this->emptyTracker?->forget($worldName);
        if($known){
            $this->changed();
        }
    }

    private function changed() : void{
        if($this->onChanged !== null && $this->host->isEnabled()){
            ($this->onChanged)();
        }
    }
}
