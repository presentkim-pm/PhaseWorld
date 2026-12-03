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
        [$folders] = $this->scan($dir);
        foreach($folders as $key => $folder){
            if(!isset($this->templates[$key]) && $this->load($folder, rtrim($dir, "/") . "/" . $folder)){
                ++$loaded;
            }
        }
        return $loaded;
    }

    /**
     * Brings the templates in line with the folders of the directory: loads the new folders, opens the loaded
     * templates again that no instance uses, and removes the ones whose folder is gone. A template that instances
     * use is not touched, closing it would break their chunks.
     *
     * @param \Closure(string) : bool $isInUse Whether instances of the template (lowercase name) are open
     */
    public function reload(string $dir, \Closure $isInUse) : ReloadResult{
        $dir = rtrim($dir, "/") . "/";
        $loaded = $refreshed = $removed = $keptInUse = $skipped = [];

        [$folders, $skipped] = $this->scan($dir);
        foreach($folders as $key => $folder){
            $path = $dir . $folder;
            if(!isset($this->templates[$key])){
                if($this->load($folder, $path)){
                    $loaded[] = $key;
                }else{
                    $skipped[] = $folder;
                }
            }elseif($this->isFrom($key, $dir)){
                if($isInUse($key)){
                    $keptInUse[] = $key;
                    continue;
                }
                // The new one is opened first, so a folder that broke keeps the old template working
                $template = $this->open($key, $path);
                if($template === null){
                    $skipped[] = $folder;
                    continue;
                }
                $this->templates[$key]->close();
                $this->templates[$key] = $template;
                $this->paths[$key] = $path;
                $refreshed[] = $key;
            }
        }

        foreach($this->templates as $key => $template){
            if(isset($folders[$key]) || !$this->isFrom($key, $dir)){
                continue;
            }
            if($isInUse($key)){
                $keptInUse[] = $key;
                continue;
            }
            $template->close();
            unset($this->templates[$key], $this->paths[$key]);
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
    }

    /**
     * The world folders of the directory by lowercase name. When folders differ only in case, the first one in the
     * alphabet is used and the others are warned about and listed second.
     *
     * @return array{array<string, string>, list<string>} lowercase name => folder name, and the ignored duplicates
     */
    private function scan(string $dir) : array{
        $duplicates = [];
        $files = scandir($dir);
        if($files === false){
            return [[], []];
        }
        sort($files, SORT_STRING);

        $folders = [];
        foreach($files as $file){
            if($file === "." || $file === ".." || !is_dir(rtrim($dir, "/") . "/" . $file)){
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

    private function isFrom(string $key, string $dir) : bool{
        return isset($this->paths[$key]) && dirname($this->paths[$key]) === rtrim($dir, "/");
    }

    private function open(string $name, string $path) : ?TemplateData{
        $matching = $this->providers->getMatchingProviders($path);
        $providerName = array_key_first($matching);
        if($providerName === null){
            $this->logger->error("Template '$name' is not loaded: no world provider matches the folder '$path'");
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
