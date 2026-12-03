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

namespace kim\present\phaseworld\world;

/**
 * The names of the templates and instances. An instance is named `<template>#<id>`, and the template name is
 * everything before the last `#`.
 */
final class InstanceName{
    public const SEPARATOR = "#";

    /** The number of random bytes of an id, shown as twice as many hex characters */
    private const ID_BYTES = 6;

    private function __construct(){}

    /** The template names are case-insensitive, they are stored and compared in lowercase */
    public static function normalizeTemplate(string $templateName) : string{
        return strtolower($templateName);
    }

    /** A template name cannot be empty or hold the separator, or its instances could not be told apart */
    public static function isValidTemplateName(string $templateName) : bool{
        return $templateName !== "" && !str_contains($templateName, self::SEPARATOR);
    }

    /** @throws \Exception if there is no source of randomness */
    public static function generate(string $templateName) : string{
        return self::normalizeTemplate($templateName) . self::SEPARATOR . bin2hex(random_bytes(self::ID_BYTES));
    }

    /**
     * Splits `template#id` at the last separator, the path or the world name before the last `/` is ignored.
     *
     * @return array{string, string}|null The template name and the id, null if it is not an instance name
     */
    public static function split(string $instanceName) : ?array{
        $instanceName = basename($instanceName);
        $position = strrpos($instanceName, self::SEPARATOR);
        if($position === false || $position === 0 || $position === strlen($instanceName) - 1){
            return null;
        }
        return [substr($instanceName, 0, $position), substr($instanceName, $position + 1)];
    }

    /** The template name of an instance name, null if it is not an instance name */
    public static function getTemplateName(string $instanceName) : ?string{
        $parts = self::split($instanceName);
        return $parts === null ? null : self::normalizeTemplate($parts[0]);
    }

    /** Whether the folder name is one that {@link generate()} makes, only such folders are removed as stale */
    public static function isGenerated(string $folderName) : bool{
        return preg_match('/^[^#]+#[0-9a-f]{' . (self::ID_BYTES * 2) . '}$/D', $folderName) === 1;
    }
}
