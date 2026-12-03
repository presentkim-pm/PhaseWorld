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

namespace kim\present\phaseworld\task;

use pocketmine\scheduler\AsyncTask;

final class AsyncDirectoryDeleteTask extends AsyncTask{
    private const CALLBACK_KEY = "onCompleted";

    /** @var list<string> */
    private readonly array $dirs;

    /**
     * @param string|list<string>                 $dirs        The directory, or the directories that are deleted one after the other
     * @param \Closure(list<string>) : void|null $onCompleted Called on the main thread with the paths that could not be
     *                                                         deleted, an empty list when everything was deleted.
     *                                                         The directories themselves if the task crashed.
     */
    public function __construct(string|array $dirs, ?\Closure $onCompleted = null){
        $this->dirs = is_string($dirs) ? [$dirs] : array_values($dirs);
        if($onCompleted !== null){
            $this->storeLocal(self::CALLBACK_KEY, $onCompleted);
        }
    }

    public function onRun() : void{
        $failed = [];
        foreach($this->dirs as $dir){
            array_push($failed, ...self::deleteDirectory($dir));
        }
        $this->setResult($failed);
    }

    public function onCompletion() : void{
        $result = $this->getResult();
        // A crashed task has no result (the server logs it), the callback still has to know that it is over
        $failed = is_array($result) ? array_values(array_filter($result, is_string(...))) : $this->dirs;

        $onCompleted = $this->fetchLocal(self::CALLBACK_KEY);
        if($onCompleted instanceof \Closure){
            $onCompleted($failed);
        }
    }

    /**
     * Deletes the directory with its contents on the current thread, symbolic links are removed but not followed.
     * It goes on after a failure, so one file that is locked does not keep the rest.
     *
     * @return list<string> The paths that could not be deleted
     */
    public static function deleteDirectory(string $dir) : array{
        if(!is_dir($dir)){
            return [];
        }

        $files = scandir($dir);
        if($files === false){
            return [$dir];
        }

        $failed = [];
        foreach(array_diff($files, ['.', '..']) as $file){
            $path = "$dir/$file";
            if(is_dir($path) && !is_link($path)){
                array_push($failed, ...self::deleteDirectory($path));
            }elseif(!@unlink($path)){
                $failed[] = $path;
            }
        }
        if(!@rmdir($dir) && !in_array($dir, $failed, true)){
            $failed[] = $dir;
        }
        return $failed;
    }
}
