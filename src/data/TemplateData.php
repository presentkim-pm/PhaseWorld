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

use pocketmine\utils\Utils;
use pocketmine\world\format\io\ChunkData;
use pocketmine\world\format\io\LoadedChunkData;
use pocketmine\world\format\io\WorldData;
use pocketmine\world\format\io\WorldProvider;
use pocketmine\world\World;

/** The chunks of a template world, read once and shared by every instance of it */
final class TemplateData{
    /** The most chunks remembered as missing when the cache has no limit */
    private const MAX_MISSING = 65536;

    /**
     * Least recently used first
     *
     * @var array<int, ChunkData> Index: World::chunkHash($x, $z)
     */
    private array $chunks = [];

    /**
     * The chunks known not to exist, oldest first. They are kept apart so that they do not take the place of real
     * chunks, and are limited by the same number ({@link MAX_MISSING} when there is no limit).
     *
     * @var array<int, true> Index: World::chunkHash($x, $z)
     */
    private array $missing = [];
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

    /** The number of chunks in memory, not counting the ones known to be missing */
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
        if(isset($this->missing[$hash])){
            return null;
        }
        if(isset($this->chunks[$hash])){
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
        if($chunk === null){
            $this->missing[$hash] = true;
            // Without a limit the missing ones are capped anyway: they are only a few bytes each, and a player flying far
            // out would otherwise grow the list for good
            if(count($this->missing) > ($this->maxChunks > 0 ? $this->maxChunks : self::MAX_MISSING)){
                unset($this->missing[array_key_first($this->missing)]);
            }
            return null;
        }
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
     * Every chunk of the template. The chunks are listed by the provider, so they are read from the disk even when they
     * are in the cache: a copy of the cached chunk is what is given then, and the others are not cached, so that going
     * through the whole map does not push the cache out. A chunk that was not cached is a new object that nothing else
     * holds, so it is given as it is and the caller may change it.
     *
     * @return \Generator<array{int, int}, LoadedChunkData, void, void>
     * @throws \LogicException if the template is closed
     */
    public function getAllChunks(bool $skipCorrupted = false, ?\Logger $logger = null) : \Generator{
        $this->assertOpen();
        return $this->generateAllChunks($skipCorrupted, $logger);
    }

    /** @return \Generator<array{int, int}, LoadedChunkData, void, void> */
    private function generateAllChunks(bool $skipCorrupted, ?\Logger $logger) : \Generator{
        foreach($this->provider->getAllChunks($skipCorrupted, $logger) as $coords => $loaded){
            $cached = $this->chunks[World::chunkHash($coords[0], $coords[1])] ?? null;
            yield $coords => new LoadedChunkData(
                $cached === null ? $loaded->getData() : self::cloneChunk($cached),
                false,
                LoadedChunkData::FIXER_FLAG_NONE
            );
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

    /** A copy of the chunk that can be changed without touching the original */
    public static function cloneChunk(ChunkData $source) : ChunkData{
        return new ChunkData(
            Utils::cloneObjectArray($source->getSubChunks()),
            $source->isPopulated(),
            Utils::cloneObjectArray($source->getEntityNBT()),
            Utils::cloneObjectArray($source->getTileNBT())
        );
    }

    /**
     * Closes the provider and drops the cache, closing again does nothing. The registry closes the templates, so
     * other plugins have no reason to call it: instances read their chunks from the template.
     *
     * @internal
     */
    public function close() : void{
        if($this->closed){
            return;
        }
        $this->closed = true;
        $this->chunks = [];
        $this->missing = [];
        $this->provider->close();
    }

    private function assertOpen() : void{
        if($this->closed){
            throw new \LogicException("The template is closed");
        }
    }
}
