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

use kim\present\phaseworld\data\TemplateData;
use kim\present\phaseworld\instance\InstanceManager;
use kim\present\phaseworld\template\TemplateRegistry;
use pocketmine\world\format\io\ChunkData;
use pocketmine\world\format\io\data\BaseNbtWorldData;
use pocketmine\world\format\io\LoadedChunkData;
use pocketmine\world\format\io\WorldData;
use pocketmine\world\format\io\WritableWorldProvider;

final class PhaseWorldProvider implements WritableWorldProvider{
    private ?TemplateData $template;
    /** Looked up once, the world data is copied for every instance */
    private static ?\ReflectionProperty $compoundProperty = null;

    private WorldData $worldData;
    private int $minY;
    private int $maxY;
    private bool $closed = false;

    public function __construct(
        private readonly string $path,
        private readonly TemplateRegistry $templates,
        private readonly InstanceManager $instances
    ){
        $templateName = InstanceName::getTemplateName($path);
        if($templateName === null){
            throw new \RuntimeException("Invalid PhaseWorld path format: $path");
        }

        $this->template = $this->templates->get($templateName);
        if($this->template === null){
            throw new \RuntimeException("Template '$templateName' not loaded (requested by $path)");
        }

        // Clone world data for this instance
        $this->worldData = new InstanceWorldData(self::cloneWorldData($this->template->getWorldData()));
        $this->worldData->setName(basename($path));

        $this->minY = $this->template->getMinY();
        $this->maxY = $this->template->getMaxY();
    }

    /**
     * Clones the template's world data for one instance.
     *
     * A plain `clone` is shallow: every clone would keep sharing the template's NBT compound, so renaming, the time,
     * the weather or the spawn of one instance would change all the others (and the template itself).
     */
    public static function cloneWorldData(WorldData $source) : WorldData{
        $clone = clone $source;
        if($clone instanceof BaseNbtWorldData){
            // PocketMine has no way to replace the compound, so the property is set by reflection
            if(!property_exists(BaseNbtWorldData::class, "compoundTag")){
                throw new \RuntimeException(
                    "This PocketMine version has no BaseNbtWorldData::\$compoundTag, PhaseWorld cannot copy the world data"
                );
            }
            self::$compoundProperty ??= new \ReflectionProperty(BaseNbtWorldData::class, "compoundTag");
            self::$compoundProperty->setValue($clone, clone $clone->getCompoundTag());
        }
        return $clone;
    }

    public function getWorldMinY() : int{
        return $this->minY;
    }

    public function getWorldMaxY() : int{
        return $this->maxY;
    }

    public function getPath() : string{
        return $this->path;
    }

    public function loadChunk(int $chunkX, int $chunkZ) : ?LoadedChunkData{
        if($this->template === null){
            return null;
        }

        $chunk = $this->template->getChunk($chunkX, $chunkZ);
        if($chunk === null){
            return null;
        }

        return new LoadedChunkData(
            TemplateData::cloneChunk($chunk),
            false,
            LoadedChunkData::FIXER_FLAG_NONE
        );
    }

    public function saveChunk(int $chunkX, int $chunkZ, ChunkData $chunkData, int $dirtyFlags) : void{
        // Zero-IO: Do nothing. Changes are kept in memory only and discarded on unload.
    }

    public function doGarbageCollection() : void{}

    public function getWorldData() : WorldData{
        return $this->worldData;
    }

    public function close() : void{
        if($this->closed){
            return;
        }
        $this->closed = true;

        $this->instances->remove(basename($this->path));
    }

    /** @return \Generator<array{int, int}, LoadedChunkData, void, void> */
    public function getAllChunks(bool $skipCorrupted = false, ?\Logger $logger = null) : \Generator{
        if($this->template === null){
            return;
        }

        // The template gives chunks that the caller may change, so they are not copied again
        yield from $this->template->getAllChunks($skipCorrupted, $logger);
    }

    public function calculateChunkCount() : int{
        return $this->template?->calculateChunkCount() ?? 0;
    }
}
