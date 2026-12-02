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

namespace kim\present\phaseworld\config;

use pocketmine\utils\Config;

final readonly class PhaseWorldConfig{

    /** Longest wait for the destination chunk of a join in seconds, in case it is never sent */
    public const DEFAULT_JOIN_FADE_MAX_WAIT = 3.0;
    private const MAX_JOIN_FADE_MAX_WAIT = 30.0;

    private function __construct(
        public float $joinFadeMaxWait,
        public bool $toast = true
    ){}

    public static function fromConfig(Config $config) : self{
        return self::fromMaxWait(
            $config->get("join-fade-max-wait", self::DEFAULT_JOIN_FADE_MAX_WAIT),
            $config->get("toast", true) === true
        );
    }

    /** Clamps the configured wait to 0 ~ 30 seconds, a value that is not a number is the default */
    public static function fromMaxWait(mixed $maxWait, bool $toast = true) : self{
        if(!is_int($maxWait) && !is_float($maxWait)){
            $maxWait = self::DEFAULT_JOIN_FADE_MAX_WAIT;
        }
        return new self(max(0.0, min(self::MAX_JOIN_FADE_MAX_WAIT, (float) $maxWait)), $toast);
    }
}
