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

namespace kim\present\phaseworld\command;

/**
 * The per player limits of creating instances with the command: how many created instances a player has open, and the
 * wait between two creations. The API is not limited by it. An instance is dropped from it when it closes, and what is
 * left of a closed one that was missed is pruned when the player is checked next, so it does not grow.
 */
final class CreateLimiter{
    /** {@link check()} says the player has as many open instances as they may have */
    public const OVER_LIMIT = "over-limit";
    /** {@link check()} says the player has to wait */
    public const COOLDOWN = "cooldown";

    /** @var array<string, array<string, true>> player key => world names of the instances the player created */
    private array $owned = [];

    /** @var array<string, float> player key => the time until which the player has to wait */
    private array $until = [];

    /**
     * @param int   $maxPerPlayer Most open instances of one player, 0 for no limit
     * @param float $cooldown     Seconds between two creations, 0 for no wait
     */
    public function __construct(private readonly int $maxPerPlayer, private readonly float $cooldown){}

    public function isActive() : bool{
        return $this->maxPerPlayer > 0 || $this->cooldown > 0.0;
    }

    /**
     * Why the player may not create an instance now, null if they may. The limit is checked before the wait.
     *
     * @param \Closure(string) : bool $isOpen Whether the instance of the world name is still open
     *
     * @return self::OVER_LIMIT|self::COOLDOWN|null
     */
    public function check(string $key, \Closure $isOpen, float $now) : ?string{
        if($this->isOverLimit($key, $isOpen)){
            return self::OVER_LIMIT;
        }
        return $this->getWait($key, $now) > 0.0 ? self::COOLDOWN : null;
    }

    /**
     * Whether the player has as many open instances as they may have
     *
     * @param \Closure(string) : bool $isOpen Whether the instance of the world name is still open
     */
    public function isOverLimit(string $key, \Closure $isOpen) : bool{
        return $this->maxPerPlayer > 0 && $this->countOpen($key, $isOpen) >= $this->maxPerPlayer;
    }

    /** Seconds the player has to wait still, 0.0 if they do not */
    public function getWait(string $key, float $now) : float{
        return max(0.0, ($this->until[$key] ?? 0.0) - $now);
    }

    /** Remembers an instance the player created, and starts their wait */
    public function record(string $key, string $worldName, float $now) : void{
        if($this->maxPerPlayer > 0){
            $this->owned[$key][$worldName] = true;
        }
        if($this->cooldown > 0.0){
            foreach($this->until as $other => $time){
                if($time <= $now){
                    unset($this->until[$other]);
                }
            }
            $this->until[$key] = $now + $this->cooldown;
        }
    }

    /** Forgets the wait of a player who left once it is over, so the list does not keep players that never come back */
    public function forgetExpired(string $key, float $now) : void{
        if(($this->until[$key] ?? 0.0) <= $now){
            unset($this->until[$key]);
        }
    }

    /** Forgets a closed instance, whoever created it */
    public function forget(string $worldName) : void{
        foreach($this->owned as $key => $worlds){
            unset($worlds[$worldName]);
            if(count($worlds) === 0){
                unset($this->owned[$key]);
            }else{
                $this->owned[$key] = $worlds;
            }
        }
    }

    /**
     * @param \Closure(string) : bool $isOpen Whether the instance of the world name is still open
     */
    private function countOpen(string $key, \Closure $isOpen) : int{
        $worlds = $this->owned[$key] ?? [];
        foreach($worlds as $worldName => $_){
            if(!$isOpen((string) $worldName)){
                unset($worlds[$worldName]);
            }
        }
        if(count($worlds) === 0){
            unset($this->owned[$key]);
        }else{
            $this->owned[$key] = $worlds;
        }
        return count($worlds);
    }
}
