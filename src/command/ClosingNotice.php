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

/** Decides which notice a player in an instance that closes gets, and moves them out first when it can */
final class ClosingNotice{
    private function __construct(){}

    /**
     * @param bool                  $disabling Whether the plugin is being disabled: the players are only told then, the
     *                                         server moves them while it unloads the world
     * @param bool                  $isCloser  Whether the player closed the instance themselves, they know already
     * @param \Closure() : bool     $move      Moves the player out, returns false if there is no world to move to or a
     *                                         plugin stopped it. It is not called while the plugin is disabling.
     *
     * @return string|null The translation key of the notice, null for no notice
     */
    public static function keyFor(bool $disabling, bool $isCloser, \Closure $move) : ?string{
        // Nobody is told they were moved when they were not
        $moved = !$disabling && $move();
        if($isCloser){
            return null;
        }
        if($disabling){
            return "phaseworld.notice.closed.disable";
        }
        // A player who could not be moved is told the instance is closing, the server moves them while it unloads
        return $moved ? "phaseworld.notice.closed" : "phaseworld.notice.closing";
    }
}
