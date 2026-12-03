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

use kim\present\phaseworld\data\TemplateData;
use kim\present\phaseworld\world\InstanceName;
use pocketmine\world\format\io\WorldProviderManager;

/** The loaded templates by name, and loading, reloading and closing them */
final class TemplateRegistry{
    /** @var array<string, TemplateData> lowercase template name => template data */
    private array $templates = [];

    /** @var array<string, string> lowercase template name => the folder it was loaded from */
    private array $paths = [];

    /** @var array<string, string> lowercase template name => the signature of its folder when it was opened */
    private array $signatures = [];

    /**
     * @param int                $maxChunks Chunks one template keeps in memory, 0 for no limit
     * @param \Closure() : void|null $onChanged Called when a template is added or removed
     */
    public function __construct(
        private readonly \Logger $logger,
        private readonly WorldProviderManager $providers,
        private readonly int $maxChunks = 0,
        private readonly ?\Closure $onChanged = null
    ){}

    public function get(string $name) : ?TemplateData{
        return $this->templates[InstanceName::normalizeTemplate($name)] ?? null;
    }

    /** @return array<string, TemplateData> lowercase template name => template data */
    public function all() : array{
        return $this->templates;
    }

    /** Loads the world folder as a template, false if it is refused or cannot be opened (the reason is logged) */
    public function load(string $name, string $path) : bool{
        $name = InstanceName::normalizeTemplate($name);
        if(!InstanceName::isValidTemplateName($name)){
            $this->logger->warning(
                "Template folder '$name' is not loaded: a template name cannot be empty or contain '"
                . InstanceName::SEPARATOR . "', because an instance is named 'template" . InstanceName::SEPARATOR
                . "id'. Rename the folder."
            );
            return false;
        }
        if(isset($this->templates[$name])){
            return false;
        }

        $template = $this->open($name, $path);
        if($template === null){
            return false;
        }

        $this->templates[$name] = $template;
        $this->paths[$name] = $path;
        $this->signatures[$name] = self::signatureOf($path);
        $this->changed();
        return true;
    }

    /**
     * Loads every world folder of the directory that is not loaded as a template yet.
     *
     * @return int The number of newly loaded templates
     */
    public function loadNew(string $dir) : int{
        $loaded = 0;
        $scanned = $this->scan($dir);
        if($scanned === null){
            $this->logger->warning("Could not read the template directory '$dir'");
            return 0;
        }
        foreach($scanned[0] as $key => $folder){
            if(!isset($this->templates[$key]) && $this->load($folder, rtrim($dir, "/") . "/" . $folder)){
                ++$loaded;
            }
        }
        return $loaded;
    }

    /**
     * Brings the templates in line with the folders of the directory: loads the new folders, opens the loaded
     * templates again that changed and that no instance uses, and removes the ones whose folder is gone. A template
     * that instances use is not touched, closing it would break their chunks.
     *
     * A template counts as changed when the signature of its folder (its level.dat and the files of db/ or region/) is not the one from when
     * it was opened, so the others are left open as they are. With $force every template without instances is opened
     * again, for a change that the signature cannot see.
     *
     * @param \Closure(string) : bool $isInUse Whether instances of the template (lowercase name) are open
     */
    public function reload(string $dir, \Closure $isInUse, bool $force = false) : ReloadResult{
        $dir = rtrim($dir, "/") . "/";
        $loaded = $refreshed = $removed = $keptInUse = $skipped = [];

        $scanned = $this->scan($dir);
        if($scanned === null){
            $this->logger->warning("Could not read the template directory '$dir', the templates are left as they are");
            return new ReloadResult(unreadable: true);
        }
        [$folders, $skipped] = $scanned;
        foreach($folders as $key => $folder){
            // A folder named with digits only ("123") is an int key of the array
            $key = (string) $key;
            $path = $dir . $folder;
            if(!isset($this->templates[$key])){
                if($this->load($folder, $path)){
                    $loaded[] = $key;
                }else{
                    $skipped[] = $folder;
                }
            }elseif($this->isFrom($key, $dir)){
                if(!$force && self::signatureOf($path) === ($this->signatures[$key] ?? null)){
                    continue;
                }
                if($isInUse($key)){
                    $keptInUse[] = $key;
                    continue;
                }
                // The old one is closed first: a database such as LevelDB is locked by the provider that has it open,
                // so the same folder cannot be opened twice
                $this->templates[$key]->close();
                $template = $this->open($key, $path);
                if($template === null){
                    // The folder broke: the old template is closed already, so it cannot be kept
                    unset($this->templates[$key], $this->paths[$key], $this->signatures[$key]);
                    $removed[] = $key;
                    $skipped[] = $folder;
                    $this->changed();
                    continue;
                }
                $this->templates[$key] = $template;
                $this->paths[$key] = $path;
                $this->signatures[$key] = self::signatureOf($path);
                $refreshed[] = $key;
            }
        }

        foreach($this->templates as $key => $template){
            $key = (string) $key;
            if(isset($folders[$key]) || !$this->isFrom($key, $dir)){
                continue;
            }
            if($isInUse($key)){
                $keptInUse[] = $key;
                continue;
            }
            $template->close();
            unset($this->templates[$key], $this->paths[$key], $this->signatures[$key]);
            $removed[] = $key;
        }

        if(count($loaded) + count($removed) > 0){
            $this->changed();
        }
        return new ReloadResult($loaded, $refreshed, $removed, $keptInUse, $skipped);
    }

    public function closeAll() : void{
        foreach($this->templates as $template){
            $template->close();
        }
        $this->templates = [];
        $this->paths = [];
        $this->signatures = [];
    }

    /**
     * The world folders of the directory by lowercase name. When folders differ only in case, the first one in the
     * alphabet is used and the others are warned about and listed second.
     *
     * @return array{array<string, string>, list<string>}|null lowercase name => folder name, and the ignored
     *                                                           duplicates; null if the directory cannot be read
     */
    private function scan(string $dir) : ?array{
        $duplicates = [];
        $files = is_dir($dir) ? @scandir($dir) : false;
        if($files === false){
            return null;
        }
        sort($files, SORT_STRING);

        $folders = [];
        foreach($files as $file){
            // A folder that starts with a dot is hidden (.git, .DS_Store...), it is not a world
            if($file[0] === "." || !is_dir(rtrim($dir, "/") . "/" . $file)){
                continue;
            }
            $key = InstanceName::normalizeTemplate($file);
            if(isset($folders[$key])){
                $this->logger->warning(
                    "Template folders '{$folders[$key]}' and '$file' differ only in case, '$file' is ignored. Rename or remove one."
                );
                $duplicates[] = $file;
                continue;
            }
            $folders[$key] = $file;
        }
        return [$folders, $duplicates];
    }

    /**
     * Tells whether a world folder changed: the newest modification time, the total size and the number of the files
     * of its `level.dat` and of the files in `db/` (Bedrock) or `region/` (Anvil), "" if there are none. The log files
     * of LevelDB are left out, the database writes them when it is opened.
     */
    private static function signatureOf(string $path) : string{
        clearstatcache();
        $path = rtrim($path, "/");
        $files = [$path . "/level.dat"];
        foreach(["db", "region"] as $sub){
            $entries = is_dir("$path/$sub") ? @scandir("$path/$sub") : false;
            foreach($entries === false ? [] : $entries as $entry){
                if($entry[0] !== "." && !str_starts_with($entry, "LOG") && $entry !== "LOCK"){
                    $files[] = "$path/$sub/$entry";
                }
            }
        }

        $newest = $size = $count = 0;
        foreach($files as $file){
            if(!is_file($file)){
                continue;
            }
            $newest = max($newest, (int) filemtime($file));
            $size += (int) filesize($file);
            ++$count;
        }
        if($count === 0){
            return "folder:" . (int) filemtime($path); // not a world that has files: the folder is all there is to compare
        }
        return "$newest:$size:$count";
    }

    private function isFrom(string $key, string $dir) : bool{
        return isset($this->paths[$key]) && dirname($this->paths[$key]) === rtrim($dir, "/");
    }

    private function open(string $name, string $path) : ?TemplateData{
        $matching = $this->providers->getMatchingProviders($path);
        $providerName = array_key_first($matching);
        if($providerName === null){
            $this->logger->warning("Folder '$name' is skipped: it is not a world that a provider can open");
            return null;
        }

        try{
            $provider = $matching[$providerName]->fromPath($path, $this->logger);
            $template = new TemplateData(
                $provider,
                clone $provider->getWorldData(),
                $provider->getWorldMinY(),
                $provider->getWorldMaxY(),
                $this->maxChunks
            );
        }catch(\Throwable $e){
            $this->logger->error("Template '$name' is not loaded: failed to open '$path': " . $e->getMessage());
            return null;
        }

        $this->logger->info("Loaded template '$name' (provider: $providerName), its chunks are read when an instance needs them");
        return $template;
    }

    private function changed() : void{
        if($this->onChanged !== null){
            ($this->onChanged)();
        }
    }
}
