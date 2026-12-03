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

use kim\present\phaseworld\instance\InstanceCloseReason;
use pocketmine\event\Event;

/**
 * Called when an instance was unloaded and is being deleted. The world is gone by then, and this cannot be cancelled:
 * to stop an instance from closing, cancel the WorldUnloadEvent. When a plugin forces the unload of an instance after
 * it cancelled that event, the pre-close hooks are not called, only this event is.
 */
final class PhaseWorldInstanceCloseEvent extends Event{

    public function __construct(
        private readonly string $instanceName,
        private readonly string $templateName,
        private readonly InstanceCloseReason $reason = InstanceCloseReason::EXTERNAL
    ){}

    /** Why the instance was closed */
    public function getReason() : InstanceCloseReason{
        return $this->reason;
    }

    /** The name of the instance, `template#id` */
    public function getInstanceName() : string{
        return $this->instanceName;
    }

    /** The name of the template, in lowercase */
    public function getTemplateName() : string{
        return $this->templateName;
    }
}
