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

use kim\present\phaseworld\PhaseWorld;
use kim\present\phaseworld\task\AsyncDirectoryDeleteTask;
use pocketmine\event\EventPriority;
use pocketmine\scheduler\ClosureTask;
use pocketmine\world\World;

/** The {@link InstanceHost} of the running plugin */
final class PluginInstanceHost implements InstanceHost{
    public function __construct(private readonly PhaseWorld $plugin){}

    public function getTick() : int{
        return $this->plugin->getServer()->getTick();
    }

    public function isEnabled() : bool{
        return $this->plugin->isEnabled();
    }

    public function getLogger() : \Logger{
        return $this->plugin->getLogger();
    }

    public function getWorldsPath() : string{
        return $this->plugin->getServer()->getDataPath() . "worlds/";
    }

    public function getWorldByName(string $worldName) : ?World{
        return $this->plugin->getServer()->getWorldManager()->getWorldByName($worldName);
    }

    public function loadWorld(string $worldName) : bool{
        return $this->plugin->getServer()->getWorldManager()->loadWorld($worldName);
    }

    public function unloadWorld(World $world, bool $force) : bool{
        return $this->plugin->getServer()->getWorldManager()->unloadWorld($world, $force);
    }

    public function getLoadedWorlds() : array{
        return array_values($this->plugin->getServer()->getWorldManager()->getWorlds());
    }

    public function listen(string $eventClass, \Closure $handler) : void{
        $this->plugin->getServer()->getPluginManager()->registerEvent(
            $eventClass,
            $handler,
            EventPriority::MONITOR,
            $this->plugin,
            true
        );
    }

    public function scheduleRepeating(\Closure $task, int $intervalTicks) : void{
        $this->plugin->getScheduler()->scheduleRepeatingTask(new ClosureTask($task), $intervalTicks);
    }

    public function submitDelete(AsyncDirectoryDeleteTask $task) : void{
        $this->plugin->getServer()->getAsyncPool()->submitTask($task);
    }
}
