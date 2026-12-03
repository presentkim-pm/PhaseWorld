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

namespace kim\present\phaseworld\data;

use pocketmine\world\format\io\ChunkData;
use pocketmine\world\format\io\LoadedChunkData;
use pocketmine\world\format\io\WorldData;
use pocketmine\world\format\io\WorldProvider;
use pocketmine\world\World;

final class TemplateData{
    /**
     * Least recently used first. The chunks that do not exist are cached as null.
     *
     * @var array<int, ?ChunkData> Index: World::chunkHash($x, $z)
     */
    private array $chunks = [];
    private bool $closed = false;

    /**
     * @param int $maxChunks The most chunks kept in memory, the least recently used one is dropped over it.
     *                       0 keeps every chunk that is loaded.
     */
    public function __construct(
        private readonly WorldProvider $provider,
        private readonly WorldData $worldData,
        private readonly int $minY,
        private readonly int $maxY,
        private readonly int $maxChunks = 0
    ){}

    public function getWorldData() : WorldData{
        return $this->worldData;
    }

    public function getMinY() : int{
        return $this->minY;
    }

    public function getMaxY() : int{
        return $this->maxY;
    }

    public function getMaxChunks() : int{
        return $this->maxChunks;
    }

    /** The number of chunks (and chunks known to be missing) in memory */
    public function getCachedChunkCount() : int{
        return count($this->chunks);
    }

    /**
     * The chunk is shared by the cache, so it must be cloned before it is changed.
     *
     * @throws \LogicException if the template is closed
     */
    public function getChunk(int $x, int $z) : ?ChunkData{
        $this->assertOpen();

        $hash = World::chunkHash($x, $z);
        if(array_key_exists($hash, $this->chunks)){
            $chunk = $this->chunks[$hash];
            if($this->maxChunks > 0){
                // Moves it to the most recently used end
                unset($this->chunks[$hash]);
                $this->chunks[$hash] = $chunk;
            }
            return $chunk;
        }

        // The provider makes a new object on every load, so it is cached as it is, without a copy
        $chunk = $this->provider->loadChunk($x, $z)?->getData();
        $this->chunks[$hash] = $chunk;
        if($this->maxChunks > 0 && count($this->chunks) > $this->maxChunks){
            $oldest = array_key_first($this->chunks);
            if($oldest !== null){
                unset($this->chunks[$oldest]);
            }
        }
        return $chunk;
    }

    /**
     * Every chunk of the template. A chunk in the cache is not read again, the others are read from the provider
     * without being cached, so that going through the whole map does not push the cache out.
     *
     * @return \Generator<array{int, int}, LoadedChunkData, void, void>
     * @throws \LogicException if the template is closed
     */
    public function getAllChunks() : \Generator{
        $this->assertOpen();
        return $this->generateAllChunks();
    }

    /** @return \Generator<array{int, int}, LoadedChunkData, void, void> */
    private function generateAllChunks() : \Generator{
        foreach($this->provider->getAllChunks() as $coords => $loaded){
            $cached = $this->chunks[World::chunkHash($coords[0], $coords[1])] ?? null;
            yield $coords => $cached === null
                ? $loaded
                : new LoadedChunkData($cached, false, LoadedChunkData::FIXER_FLAG_NONE);
        }
    }

    /** @throws \LogicException if the template is closed */
    public function calculateChunkCount() : int{
        $this->assertOpen();
        return $this->provider->calculateChunkCount();
    }

    public function isClosed() : bool{
        return $this->closed;
    }

    /** Closes the provider and drops the cache, closing again does nothing */
    public function close() : void{
        if($this->closed){
            return;
        }
        $this->closed = true;
        $this->chunks = [];
        $this->provider->close();
    }

    private function assertOpen() : void{
        if($this->closed){
            throw new \LogicException("The template is closed");
        }
    }
}
