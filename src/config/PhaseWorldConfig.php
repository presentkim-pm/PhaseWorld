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

use kim\present\configreader\ConfigReader;
use pocketmine\utils\Config;

final readonly class PhaseWorldConfig{

    /** Longest wait for the destination chunk of a join in seconds, in case it is never sent */
    public const DEFAULT_JOIN_FADE_MAX_WAIT = 3.0;
    private const MAX_JOIN_FADE_MAX_WAIT = 30.0;

    public function __construct(
        /** Longest time to keep the join fade while the destination chunk is not sent, in seconds */
        public float $joinFadeMaxWait = self::DEFAULT_JOIN_FADE_MAX_WAIT,
        /** Whether the arrival in an instance is shown as a toast */
        public bool $toast = true,
        /** Whether the feedback sounds are played at all */
        public bool $feedbackSound = true,
        /** Whether players can toggle their own feedback sound with the command */
        public bool $playerFeedbackToggle = false,
        /** Whether the hint is shown the first time a player uses a feature */
        public bool $firstUseHint = true,
        /** The most instances open at once, 0 for no limit */
        public int $maxInstances = 0,
        /** Seconds an instance may stay without players before it is closed, 0 to never close it */
        public float $emptyInstanceTimeout = 0.0,
        /** The most chunks one template keeps in memory, 0 for no limit */
        public int $templateCacheMaxChunks = 0
    ){}

    /** Reads the config, the warnings about wrong values go to the logger when it is given */
    public static function fromConfig(Config $config, ?\Logger $logger = null) : self{
        $reader = ConfigReader::fromConfig($config);
        $result = self::fromReader($reader);
        if($logger !== null){
            $reader->logWarnings($logger);
        }
        return $result;
    }

    /** A value of the wrong type is the default, and a value out of range is clamped, with a warning on the reader */
    public static function fromReader(ConfigReader $reader) : self{
        return new self(
            $reader->float("join-fade-max-wait", self::DEFAULT_JOIN_FADE_MAX_WAIT, 0.0, self::MAX_JOIN_FADE_MAX_WAIT),
            $reader->bool("toast", true),
            $reader->bool("feedback-sound", true),
            $reader->bool("player-feedback-toggle", false),
            $reader->bool("first-use-hint", true),
            $reader->int("max-instances", 0, 0),
            $reader->float("empty-instance-timeout", 0.0, 0.0),
            $reader->int("template-cache-max-chunks", 0, 0)
        );
    }
}
