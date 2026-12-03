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

use kim\present\phaseworld\instance\InstanceManager;
use kim\present\phaseworld\PhaseWorld;
use kim\present\phaseworld\template\TemplateRegistry;
use pocketmine\world\format\io\WorldProvider;
use pocketmine\world\format\io\WorldProviderManager;
use pocketmine\world\format\io\WorldProviderManagerEntry;

final class PhaseProviderEntry extends WorldProviderManagerEntry{
    public function __construct(
        private readonly TemplateRegistry $templates,
        private readonly InstanceManager $instances
    ){
        parent::__construct(function(string $path) use ($templates) : bool{
            // The world has to be in the instance directory itself, not just have it somewhere in its path
            $normalizedPath = str_replace("\\", "/", $path);
            if(basename(dirname($normalizedPath)) !== rtrim(PhaseWorld::PHASE_INSTANCE_DIR, "/")){
                return false;
            }

            // Check name pattern: template#id
            $templateName = InstanceName::getTemplateName($path);
            return $templateName !== null && $templates->get($templateName) !== null;
        });
    }

    /**
     * Registers the `phase` provider unless an earlier enable of the plugin did already: the registries stay the same
     * when the plugin is enabled again, so that entry keeps working, and registering again would throw.
     *
     * @return bool Whether the provider was registered now
     */
    public static function register(
        WorldProviderManager $manager,
        TemplateRegistry $templates,
        InstanceManager $instances
    ) : bool{
        if($manager->getProviderByName("phase") instanceof self){
            return false;
        }
        $manager->addProvider(new self($templates, $instances), "phase");
        return true;
    }

    public function fromPath(string $path, \Logger $logger) : WorldProvider{
        return new PhaseWorldProvider($path, $this->templates, $this->instances);
    }
}
