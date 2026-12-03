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

use pocketmine\math\Vector3;
use pocketmine\world\format\io\WorldData;

/**
 * The world data of an instance. It is a clone of the template's, and a clone keeps the path of the template's
 * level.dat, so saving it would overwrite the template with the instance's name and time. Saving is a no-op here:
 * changes stay in the cloned data in memory, like the chunks.
 */
final class InstanceWorldData implements WorldData{

    public function __construct(private readonly WorldData $data){}

    public function save() : void{
        // Never written: the instance is discarded when it is unloaded
    }

    public function getName() : string{
        return $this->data->getName();
    }

    public function setName(string $value) : void{
        $this->data->setName($value);
    }

    public function getGenerator() : string{
        return $this->data->getGenerator();
    }

    public function getGeneratorOptions() : string{
        return $this->data->getGeneratorOptions();
    }

    public function getSeed() : int{
        return $this->data->getSeed();
    }

    public function getTime() : int{
        return $this->data->getTime();
    }

    public function setTime(int $value) : void{
        $this->data->setTime($value);
    }

    public function getSpawn() : Vector3{
        return $this->data->getSpawn();
    }

    public function setSpawn(Vector3 $pos) : void{
        $this->data->setSpawn($pos);
    }

    public function getDifficulty() : int{
        return $this->data->getDifficulty();
    }

    public function setDifficulty(int $difficulty) : void{
        $this->data->setDifficulty($difficulty);
    }

    public function getRainTime() : int{
        return $this->data->getRainTime();
    }

    public function setRainTime(int $ticks) : void{
        $this->data->setRainTime($ticks);
    }

    public function getRainLevel() : float{
        return $this->data->getRainLevel();
    }

    public function setRainLevel(float $level) : void{
        $this->data->setRainLevel($level);
    }

    public function getLightningTime() : int{
        return $this->data->getLightningTime();
    }

    public function setLightningTime(int $ticks) : void{
        $this->data->setLightningTime($ticks);
    }

    public function getLightningLevel() : float{
        return $this->data->getLightningLevel();
    }

    public function setLightningLevel(float $level) : void{
        $this->data->setLightningLevel($level);
    }
}
