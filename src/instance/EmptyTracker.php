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

/** Remembers since when each instance has no players, to tell the ones that were empty for long enough */
final class EmptyTracker{
    /** @var array<string, int> key => the tick since which it is empty */
    private array $since = [];

    public function __construct(private readonly int $timeoutTicks){}

    /** Starts counting for the key, if it is not counted yet */
    public function begin(string $key, int $now) : void{
        $this->since[$key] ??= $now;
    }

    /** Whether the key was empty for the timeout. A key that is not empty is not counted anymore. */
    public function isExpired(string $key, bool $empty, int $now) : bool{
        if(!$empty){
            unset($this->since[$key]);
            return false;
        }
        $this->begin($key, $now);
        return $now - $this->since[$key] >= $this->timeoutTicks;
    }

    /** Waits for another timeout, if the key is still counted */
    public function restart(string $key, int $now) : void{
        if(isset($this->since[$key])){
            $this->since[$key] = $now;
        }
    }

    public function forget(string $key) : void{
        unset($this->since[$key]);
    }

    public function count() : int{
        return count($this->since);
    }
}
