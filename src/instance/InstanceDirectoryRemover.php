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

namespace kim\present\phaseworld\instance;

use kim\present\phaseworld\task\AsyncDirectoryDeleteTask;

/**
 * Deletes the folders of the closed instances: an empty folder at once, the others in the background while the plugin
 * is enabled, and at once while it is shutting down. A folder is never deleted twice at the same time.
 */
final class InstanceDirectoryRemover{
    /** @var array<string, true> directory => true, the directories that are being deleted in the background */
    private array $deleting = [];

    public function __construct(private readonly InstanceHost $host){}

    /** Deletes the directory unless it is being deleted already, and tells when something could not be deleted */
    public function delete(string $instanceName, string $worldDir) : void{
        if(isset($this->deleting[$worldDir])){
            return;
        }

        // An instance that was never written has an empty folder, which is not worth a task
        $entries = is_dir($worldDir) ? @scandir($worldDir) : false;
        if($entries !== false && count($entries) <= 2){
            if(!@rmdir($worldDir)){
                $this->warn($instanceName, [$worldDir]);
            }
            return;
        }

        if($this->host->isEnabled()){
            $this->deleting[$worldDir] = true;
            $this->host->submitDelete(new AsyncDirectoryDeleteTask(
                $worldDir,
                function(array $failed) use ($worldDir, $instanceName) : void{
                    unset($this->deleting[$worldDir]);
                    $this->warn($instanceName, $failed);
                }
            ));
        }else{
            // While the server is shutting down the async pool may not run the task anymore
            $this->warn($instanceName, AsyncDirectoryDeleteTask::deleteDirectory($worldDir));
        }
    }

    /** Whether the directory is being deleted in the background */
    public function isDeleting(string $worldDir) : bool{
        return isset($this->deleting[$worldDir]);
    }

    /** @param list<string> $failed */
    private function warn(string $instanceName, array $failed) : void{
        if(count($failed) === 0){
            return;
        }
        $this->host->getLogger()->warning(
            "Could not delete " . count($failed) . " file(s) of the instance '$instanceName', "
            . "delete the folder by hand: " . implode(", ", array_slice($failed, 0, 3)) . (count($failed) > 3 ? ", ..." : "")
        );
    }
}
