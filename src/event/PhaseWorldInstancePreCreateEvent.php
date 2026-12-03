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

namespace kim\present\phaseworld\event;

use pocketmine\event\Cancellable;
use pocketmine\event\CancellableTrait;
use pocketmine\event\Event;

/** Called before the directory and the world of a new instance are made, when its name is chosen, cancel it to refuse the instance */
final class PhaseWorldInstancePreCreateEvent extends Event implements Cancellable{
    use CancellableTrait;

    public function __construct(
        private readonly string $templateName,
        private readonly string $instanceName = ""
    ){}

    /** The name the instance will get, `template#id` (empty if the event was made without it) */
    public function getInstanceName() : string{
        return $this->instanceName;
    }

    /** The name of the template, in lowercase */
    public function getTemplateName() : string{
        return $this->templateName;
    }
}
