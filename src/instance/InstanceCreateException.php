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

/** Thrown by PhaseWorld::createInstanceOrThrow() when no instance could be created, getReason() tells why */
final class InstanceCreateException extends \RuntimeException{
    /** There is no loaded template of the name */
    public const TEMPLATE_NOT_FOUND = "template-not-found";
    /** `max-instances` instances are open already */
    public const LIMIT_REACHED = "limit-reached";
    /** A plugin cancelled the PhaseWorldInstancePreCreateEvent */
    public const CANCELLED = "cancelled";
    /** The directory of the instance could not be made */
    public const DIRECTORY_FAILED = "directory-failed";
    /** The server could not load the world of the instance */
    public const LOAD_FAILED = "load-failed";

    /**
     * @param self::* $reason
     */
    private function __construct(
        private readonly string $reason,
        private readonly string $templateName,
        string $message,
        ?\Throwable $previous = null
    ){
        parent::__construct($message, 0, $previous);
    }

    /** @return self::* */
    public function getReason() : string{
        return $this->reason;
    }

    /** The name of the template that the instance was to be created from, in lowercase */
    public function getTemplateName() : string{
        return $this->templateName;
    }

    /** @param self::* $reason */
    public static function of(string $reason, string $templateName, string $detail = "", ?\Throwable $previous = null) : self{
        $message = match($reason){
            self::TEMPLATE_NOT_FOUND => "Template '$templateName' is not loaded",
            self::LIMIT_REACHED => "Cannot create an instance of '$templateName': the limit of instances is reached",
            self::CANCELLED => "Creating an instance of '$templateName' was cancelled by a plugin",
            self::DIRECTORY_FAILED => "Could not make the directory of an instance of '$templateName'",
            self::LOAD_FAILED => "Could not load the world of an instance of '$templateName'"
        };
        return new self($reason, $templateName, $detail === "" ? $message : "$message: $detail", $previous);
    }
}
