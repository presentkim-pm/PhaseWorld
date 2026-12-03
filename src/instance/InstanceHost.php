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

use kim\present\phaseworld\task\AsyncDirectoryDeleteTask;
use pocketmine\event\Event;
use pocketmine\world\World;

/**
 * What the instance manager needs from the server and the plugin, nothing more. The plugin implements it with
 * {@link PluginInstanceHost}, the tests with a fake, so the manager can be tested without a running server.
 */
interface InstanceHost{
    /** The current server tick */
    public function getTick() : int;

    /** Whether the plugin is enabled, a disabled one cannot use the async pool or the scheduler anymore */
    public function isEnabled() : bool;

    public function getLogger() : \Logger;

    /** The `worlds/` directory of the server, with a trailing slash */
    public function getWorldsPath() : string;

    public function getWorldByName(string $worldName) : ?World;

    public function loadWorld(string $worldName) : bool;

    public function unloadWorld(World $world, bool $force) : bool;

    /** @return list<World> */
    public function getLoadedWorlds() : array;

    /**
     * Listens to the event at the MONITOR priority, cancelled events included
     *
     * @template TEvent of Event
     * @param class-string<TEvent>      $eventClass
     * @param \Closure(TEvent) : void   $handler
     */
    public function listen(string $eventClass, \Closure $handler) : void;

    /** @param \Closure() : void $task */
    public function scheduleRepeating(\Closure $task, int $intervalTicks) : void;

    public function submitDelete(AsyncDirectoryDeleteTask $task) : void;
}
