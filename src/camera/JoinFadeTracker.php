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

namespace kim\present\phaseworld\camera;

use kim\present\cameraapi\Camera;
use kim\present\cameraapi\command\CameraFade;
use kim\present\phaseworld\PhaseWorld;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerPostChunkSendEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\scheduler\ClosureTask;
use pocketmine\world\World;

/**
 * Teleports a player to a world behind a camera fade, and releases the fade when the chunk the player arrives in is sent
 * (or when the longest wait is over), instead of after a fixed time.
 *
 * Without CameraAPI the player is teleported at once.
 *
 * A player has one pending join: a new teleport replaces the previous one, and the callback of the replaced one is never
 * called (neither is the one of a player who quit).
 */
final class JoinFadeTracker implements Listener{

    /** The fade-in must be over before the fade is released, or the player sees the destination before it is dark */
    private const FADE_IN_SECONDS = 0.3;
    private const FADE_OUT_SECONDS = 0.3;

    /** @var array<int, PendingJoin> player id => the join that waits for its chunk */
    private array $pending = [];

    /** @var array<string, int> world name => how many joins wait to arrive in it */
    private array $joiningCounts = [];

    public function __construct(
        private readonly PhaseWorld $plugin,
        private readonly float $maxWaitSeconds
    ){}

    /**
     * Teleports the player to the safe spawn of the world, or to the safe place nearest to $near, and calls $onArrived
     * when the fade is released.
     *
     * @param \Closure(Player, bool) : void $onArrived Receives whether the player is still in the world
     *
     * @return bool false if another plugin cancelled the teleport: the player stays, the fade is released at once and
     *              $onArrived gets false (without CameraAPI it is not called)
     */
    public function teleport(Player $player, World $world, \Closure $onArrived, ?Vector3 $near = null) : bool{
        $spawn = $world->getSafeSpawn($near);
        if(!class_exists(Camera::class)){
            if(!$player->teleport($spawn)){
                return false;
            }
            $onArrived($player, true);
            return true;
        }

        $this->cancel($player);
        // The fade stays dark for the longest wait at most, the release below replaces it.
        // A fade lasts 10 seconds at most (CameraAPI 3.0 throws above it), a longer wait ends with the release.
        Camera::of($player)->apply(
            CameraFade::create()
                      ->in(self::FADE_IN_SECONDS)
                      ->stay(min($this->maxWaitSeconds, CameraFade::MAX_SECONDS))
                      ->out(self::FADE_OUT_SECONDS)
        );
        $teleported = $player->teleport($spawn);

        $join = new PendingJoin(
            $world->getFolderName(),
            $spawn->getFloorX() >> 4,
            $spawn->getFloorZ() >> 4,
            $this->plugin->getServer()->getTick(),
            $onArrived
        );
        $this->pending[$player->getId()] = $join;
        $this->countJoining($join->worldName, 1);
        if(!$teleported){
            // Cancelled by another plugin: the normal release ends the fade at once. $onArrived is told the player did
            // not arrive, so a callback that only reacts to an arrival does nothing.
            $this->release($player, $join);
            return false;
        }

        // The longest wait
        $this->scheduleRelease(
            max(self::secondsToTicks(self::FADE_IN_SECONDS), self::secondsToTicks($this->maxWaitSeconds)),
            $player,
            $join
        );
        if($player->hasReceivedChunk($join->chunkX, $join->chunkZ)){
            $this->onChunkReady($player, $join); // e.g. the player was in the world already
        }
        return true;
    }

    /** Whether a player is on the way to the world, which then is not empty even if nobody is in it yet */
    public function isJoining(string $worldName) : bool{
        return isset($this->joiningCounts[$worldName]);
    }

    public function onPostChunkSend(PlayerPostChunkSendEvent $event) : void{
        $player = $event->getPlayer();
        $join = $this->pending[$player->getId()] ?? null;
        if($join !== null && $join->chunkX === $event->getChunkX() && $join->chunkZ === $event->getChunkZ()){
            $this->onChunkReady($player, $join);
        }
    }

    public function onPlayerQuit(PlayerQuitEvent $event) : void{
        $this->drop($event->getPlayer());
    }

    /**
     * Forgets the pending join of the player. A new move replaces the previous one without a word: its fade is taken
     * over by the new fade, and its callback is dropped without being called.
     */
    private function cancel(Player $player) : void{
        $this->drop($player);
    }

    /** Forgets the pending join of the player and lets go of its callback */
    private function drop(Player $player) : void{
        $join = $this->pending[$player->getId()] ?? null;
        if($join === null){
            return;
        }
        $join->onArrived = null;
        $this->take($player, $join);
    }

    /** Removes the join from the pending ones */
    private function take(Player $player, PendingJoin $join) : void{
        unset($this->pending[$player->getId()]);
        $this->countJoining($join->worldName, -1);
    }

    private function countJoining(string $worldName, int $change) : void{
        $count = ($this->joiningCounts[$worldName] ?? 0) + $change;
        if($count > 0){
            $this->joiningCounts[$worldName] = $count;
        }else{
            unset($this->joiningCounts[$worldName]);
        }
    }

    private function onChunkReady(Player $player, PendingJoin $join) : void{
        if($join->releaseScheduled){
            return;
        }
        $join->releaseScheduled = true;
        $elapsed = $this->plugin->getServer()->getTick() - $join->startTick;
        $wait = max(0, self::secondsToTicks(self::FADE_IN_SECONDS) - $elapsed);
        if($wait === 0){
            $this->release($player, $join);
            return;
        }
        $this->scheduleRelease($wait, $player, $join);
    }

    /** Releases the join later, the task does not keep a player who left in the meantime in memory */
    private function scheduleRelease(int $delayTicks, Player $player, PendingJoin $join) : void{
        $reference = \WeakReference::create($player);
        $this->schedule($delayTicks, function() use ($reference, $join) : void{
            $player = $reference->get();
            if($player !== null){
                $this->release($player, $join);
            }
        });
    }

    private function release(Player $player, PendingJoin $join) : void{
        if(($this->pending[$player->getId()] ?? null) !== $join){
            return; // released already, or replaced by a newer join
        }
        $this->take($player, $join);
        $onArrived = $join->onArrived;
        $join->onArrived = null;
        if(!$player->isConnected() || $onArrived === null){
            return;
        }

        // The screen is dark already: only the fade-out is left
        Camera::of($player)->apply(
            CameraFade::create()
                      ->in(0.0)
                      ->stay(0.0)
                      ->out(self::FADE_OUT_SECONDS)
        );
        $onArrived($player, $player->getWorld()->getFolderName() === $join->worldName);
    }

    /** @param \Closure() : void $task */
    private function schedule(int $delayTicks, \Closure $task) : void{
        $this->plugin->getScheduler()->scheduleDelayedTask(new ClosureTask($task), max(1, $delayTicks));
    }

    private static function secondsToTicks(float $seconds) : int{
        return (int) ceil($seconds * 20);
    }
}
