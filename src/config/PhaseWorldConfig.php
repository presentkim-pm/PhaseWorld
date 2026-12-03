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
    /** The shortest `empty-instance-timeout` that is not 0, so a player who is still joining is never cut off */
    public const MIN_EMPTY_INSTANCE_TIMEOUT = 10.0;
    /** Seconds the timeout has to be longer than the longest join wait */
    private const EMPTY_TIMEOUT_MARGIN = 5.0;

    /** Every key of config.yml, a key that is not here is warned about as a typo */
    public const KNOWN_KEYS = [
        "join-fade-max-wait",
        "toast",
        "feedback-sound",
        "player-feedback-toggle",
        "first-use-hint",
        "max-instances",
        "max-instances-per-player",
        "create-cooldown",
        "empty-instance-timeout",
        "template-cache-max-chunks"
    ];
    private const MAX_CREATE_COOLDOWN = 3600.0;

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
        public int $templateCacheMaxChunks = 0,
        /** The most open instances one player can have made with the command, 0 for no limit */
        public int $maxInstancesPerPlayer = 0,
        /** Seconds a player has to wait between two creations with the command, 0 for no wait */
        public float $createCooldown = 0.0
    ){}

    /**
     * The keys of the config that are not known, each with the known key it is most likely meant to be (null if none is
     * close).
     *
     * @param array<array-key, mixed> $data The content of the config
     *
     * @return array<string, string|null> unknown key => the closest known key
     */
    public static function findUnknownKeys(array $data) : array{
        $unknown = [];
        foreach(array_keys($data) as $key){
            $key = (string) $key;
            if(in_array($key, self::KNOWN_KEYS, true)){
                continue;
            }
            $closest = null;
            $distance = 4; // up to 3 edits
            foreach(self::KNOWN_KEYS as $known){
                $d = levenshtein(strtolower($key), $known);
                if($d < $distance){
                    $distance = $d;
                    $closest = $known;
                }
            }
            $unknown[$key] = $closest;
        }
        return $unknown;
    }

    /** One line that tells the settings in effect, for the log of the start */
    public function summarize() : string{
        $on = static fn(bool $value) : string => $value ? "on" : "off";
        $zero = static fn(int|float $value, string $unit = "") : string => $value > 0 ? $value . $unit : "off";
        return "Settings: toast " . $on($this->toast)
            . ", feedback-sound " . $on($this->feedbackSound)
            . ", player-feedback-toggle " . $on($this->playerFeedbackToggle)
            . ", first-use-hint " . $on($this->firstUseHint)
            . ", max-instances " . $zero($this->maxInstances)
            . ", max-instances-per-player " . $zero($this->maxInstancesPerPlayer)
            . ", create-cooldown " . $zero($this->createCooldown, "s")
            . ", empty-instance-timeout " . $zero($this->emptyInstanceTimeout, "s")
            . ", template-cache-max-chunks " . $zero($this->templateCacheMaxChunks)
            . ", join-fade-max-wait " . $this->joinFadeMaxWait . "s";
    }

    /** Reads the config, the warnings about wrong values go to the logger when it is given */
    public static function fromConfig(Config $config, ?\Logger $logger = null) : self{
        $reader = ConfigReader::fromConfig($config);
        $result = self::fromReader($reader);
        if($logger !== null){
            $reader->logWarnings($logger);
            foreach(self::findUnknownKeys($config->getAll()) as $key => $closest){
                $logger->warning("Unknown key '$key' in config.yml is ignored" . ($closest === null ? "" : ", did you mean '$closest'?"));
            }
        }
        return $result;
    }

    /** A value of the wrong type is the default, and a value out of range is clamped, with a warning on the reader */
    public static function fromReader(ConfigReader $reader) : self{
        $joinFadeMaxWait = $reader->float("join-fade-max-wait", self::DEFAULT_JOIN_FADE_MAX_WAIT, 0.0, self::MAX_JOIN_FADE_MAX_WAIT);
        $emptyTimeout = $reader->float("empty-instance-timeout", 0.0, 0.0);
        $minTimeout = max(self::MIN_EMPTY_INSTANCE_TIMEOUT, $joinFadeMaxWait + self::EMPTY_TIMEOUT_MARGIN);
        if($emptyTimeout > 0.0 && $emptyTimeout < $minTimeout){
            // A creator needs time to arrive: a timeout shorter than the join wait would close the instance under them
            $reader->warn("empty-instance-timeout", "$emptyTimeout is too short, using $minTimeout (join-fade-max-wait + "
                . self::EMPTY_TIMEOUT_MARGIN . " seconds, at least " . self::MIN_EMPTY_INSTANCE_TIMEOUT . ")");
            $emptyTimeout = $minTimeout;
        }
        $maxInstances = $reader->int("max-instances", 0, 0);
        $maxPerPlayer = $reader->int("max-instances-per-player", 0, 0);
        if($maxInstances > 0 && $maxPerPlayer > $maxInstances){
            // Not changed: the lower one applies, and a player is stopped by max-instances first
            $reader->warn("max-instances-per-player", "$maxPerPlayer is above max-instances ($maxInstances), so max-instances is the limit that applies");
        }
        return new self(
            $joinFadeMaxWait,
            $reader->bool("toast", true),
            $reader->bool("feedback-sound", true),
            $reader->bool("player-feedback-toggle", false),
            $reader->bool("first-use-hint", true),
            $maxInstances,
            $emptyTimeout,
            $reader->int("template-cache-max-chunks", 0, 0),
            $maxPerPlayer,
            $reader->float("create-cooldown", 0.0, 0.0, self::MAX_CREATE_COOLDOWN)
        );
    }
}
