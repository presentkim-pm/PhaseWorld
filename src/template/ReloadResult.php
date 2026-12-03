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

namespace kim\present\phaseworld\template;

/** What a reload did to the templates, every list holds template names (folder names for the skipped ones) */
final readonly class ReloadResult{

    /** @var list<string> */
    public array $loaded;
    /** @var list<string> */
    public array $refreshed;
    /** @var list<string> */
    public array $removed;
    /** @var list<string> */
    public array $keptInUse;
    /** @var list<string> */
    public array $skipped;

    /**
     * Every name is made a string: a template named with digits only is an int when it comes out of an array key.
     *
     * @param array<array-key, int|string> $loaded    New template folders that were loaded
     * @param array<array-key, int|string> $refreshed Loaded templates without instances that were opened again
     * @param array<array-key, int|string> $removed   Loaded templates without instances whose folder is gone
     * @param array<array-key, int|string> $keptInUse Templates with open instances, they are left as they are until the instances close
     * @param array<array-key, int|string> $skipped   Folders that could not be used: rejected name, failed to open, or a duplicate
     * @param bool                         $unreadable The template directory could not be read, nothing was changed
     */
    public function __construct(
        array $loaded = [],
        array $refreshed = [],
        array $removed = [],
        array $keptInUse = [],
        array $skipped = [],
        public bool $unreadable = false
    ){
        $this->loaded = array_values(array_map(strval(...), $loaded));
        $this->refreshed = array_values(array_map(strval(...), $refreshed));
        $this->removed = array_values(array_map(strval(...), $removed));
        $this->keptInUse = array_values(array_map(strval(...), $keptInUse));
        $this->skipped = array_values(array_map(strval(...), $skipped));
    }

    /** Whether the reload changed which templates there are, or their content */
    public function hasChanges() : bool{
        return count($this->loaded) + count($this->refreshed) + count($this->removed) > 0;
    }
}
