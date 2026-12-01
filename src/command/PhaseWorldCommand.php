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

namespace kim\present\phaseworld\command;

use kim\present\cameraapi\Camera;
use kim\present\libasynform\SimpleForm;
use kim\present\phaseworld\PhaseWorld;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\form\FormValidationException;
use pocketmine\player\Player;
use pocketmine\world\World;
use SOFe\AwaitGenerator\Await;

final class PhaseWorldCommand extends Command{

    public function __construct(
        private readonly PhaseWorld $plugin
    ){
        parent::__construct(
            "phaseworld",
            "PhaseWorld main command",
            "/phaseworld <list|create|join|close|reload>",
            ["phase"]
        );
        $this->setPermission("phaseworld.command");
    }

    public function execute(CommandSender $sender, string $commandLabel, array $args) : void{
        match (strtolower(array_shift($args) ?? "")) {
            "list" => $this->executeList($sender, $args),
            "create" => $this->executeCreate($sender, $args),
            "join" => $this->executeJoin($sender, $args),
            "close" => $this->executeClose($sender, $args),
            "reload" => $this->executeReload($sender),
            default => $this->sendMessage($sender, "phaseworld.command.usage")
        };
    }

    /** @param string[] $args */
    private function executeList(CommandSender $sender, array $args) : void{
        $type = strtolower($args[0] ?? "");
        if(!in_array($type, ["", "template", "instance"], true)){
            $this->sendMessage($sender, "phaseworld.command.list.usage");
            return;
        }

        if($type !== "instance"){
            $templateNames = array_keys($this->plugin->getTemplates());
            $this->sendMessage($sender, "phaseworld.command.list.templates", [
                count($templateNames),
                implode(", ", $templateNames)
            ]);
        }
        if($type !== "template"){
            $instanceNames = $this->plugin->getInstanceNames();
            $this->sendMessage($sender, "phaseworld.command.list.instances", [
                count($instanceNames),
                implode(", ", $instanceNames)
            ]);
        }
    }

    /** @param string[] $args */
    private function executeCreate(CommandSender $sender, array $args) : void{
        if(($args[0] ?? "") === ""){
            if($sender instanceof Player){
                $this->sendTemplateListForm($sender);
            }else{
                $this->sendMessage($sender, "phaseworld.command.create.usage");
            }
            return;
        }

        $templateName = strtolower($args[0]);
        if($this->plugin->getTemplate($templateName) === null){
            $this->sendMessage($sender, "phaseworld.command.create.notFound", [$templateName]);
            return;
        }

        $this->createInstance($sender, $templateName);
    }

    /** @param string[] $args */
    private function executeJoin(CommandSender $sender, array $args) : void{
        if(!$sender instanceof Player){
            $this->sendMessage($sender, "phaseworld.command.onlyPlayer");
            return;
        }

        if(($args[0] ?? "") === ""){
            $this->sendInstanceListForm($sender);
            return;
        }

        $world = $this->plugin->getInstanceWorld($args[0]);
        if($world === null){
            $this->sendMessage($sender, "phaseworld.command.instance.notFound", [$args[0]]);
            return;
        }

        $this->teleportToInstance($sender, $world);
    }

    /** @param string[] $args */
    private function executeClose(CommandSender $sender, array $args) : void{
        $instanceName = $args[0] ?? "";
        if($instanceName === ""){
            // Without a name, a player closes the instance they are in
            $world = $sender instanceof Player ? $sender->getWorld() : null;
            if($world === null || $this->plugin->getInstanceWorld($world->getFolderName()) !== $world){
                $this->sendMessage($sender, "phaseworld.command.close.usage");
                return;
            }
            $instanceName = basename($world->getFolderName());
        }

        $instanceName = basename($instanceName);
        if($this->plugin->getInstanceWorld($instanceName) === null){
            $this->sendMessage($sender, "phaseworld.command.instance.notFound", [$instanceName]);
            return;
        }

        if($this->plugin->closeInstance($instanceName)){
            $this->sendMessage($sender, "phaseworld.command.close.success", [$instanceName]);
        }else{
            $this->sendMessage($sender, "phaseworld.command.close.failed", [$instanceName]);
        }
    }

    private function executeReload(CommandSender $sender) : void{
        $loaded = $this->plugin->loadTemplatesFromDirectory($this->plugin->getDataFolder() . "templates/");
        $this->sendMessage($sender, "phaseworld.command.reload.success", [$loaded]);
    }

    /** Creates an instance of the template, and moves the sender into it if it is a player */
    private function createInstance(CommandSender $sender, string $templateName) : void{
        $worldName = $this->plugin->createInstance($templateName);
        if($worldName === null){
            $this->sendMessage($sender, "phaseworld.command.create.failed", [$templateName]);
            return;
        }

        $this->sendMessage($sender, "phaseworld.command.create.success", [basename($worldName)]);
        $world = $this->plugin->getServer()->getWorldManager()->getWorldByName($worldName);
        if($sender instanceof Player && $world !== null){
            $this->teleportToInstance($sender, $world);
        }
    }

    public function sendTemplateListForm(Player $player) : void{
        Await::f2c(function() use ($player){
            $templateNames = array_keys($this->plugin->getTemplates());

            $form = SimpleForm::create(
                $this->translate("phaseworld.form.create.title", [], $player),
                $this->translate("phaseworld.form.create.content", [], $player)
            );
            foreach($templateNames as $name){
                $form->addButton($name);
            }

            $response = yield from $form->send($player);
            if($response !== null && isset($templateNames[$response])){
                $this->createInstance($player, $templateNames[$response]);
            }
        }, null, [FormValidationException::class => static function() : void{}]);
    }

    public function sendInstanceListForm(Player $player) : void{
        Await::f2c(function() use ($player){
            $instanceNames = $this->plugin->getInstanceNames();

            $form = SimpleForm::create(
                $this->translate("phaseworld.form.join.title", [], $player),
                $this->translate("phaseworld.form.join.content", [], $player)
            );
            foreach($instanceNames as $name){
                $form->addButton($name);
            }

            $response = yield from $form->send($player);
            if($response !== null && isset($instanceNames[$response])){
                // The instance may have been closed while the form was open
                $world = $this->plugin->getInstanceWorld($instanceNames[$response]);
                if($world === null){
                    $this->sendMessage($player, "phaseworld.command.instance.notFound", [$instanceNames[$response]]);
                    return;
                }
                $this->teleportToInstance($player, $world);
            }
        }, null, [FormValidationException::class => static function() : void{}]);
    }

    /**
     * Teleports the player to the given world's safe spawn with a short camera fade effect.
     */
    private function teleportToInstance(Player $player, World $world) : void{
        // Apply a quick fade transition using CameraAPI
        if(class_exists(Camera::class)){
            Camera::of($player)
                  ->fade()
                  ->in(0.3)
                  ->stay(0.1)
                  ->out(0.3)
                  ->send();
        }

        $player->teleport($world->getSafeSpawn());
        $this->sendMessage($player, "phaseworld.command.join.success", [basename($world->getFolderName())]);
    }

    /** @param array<int|string, string|int> $params */
    private function translate(string $key, array $params, CommandSender $sender) : string{
        return $this->plugin->translate($key, $params, $sender);
    }

    /** @param array<int|string, string|int> $params */
    private function sendMessage(CommandSender $sender, string $key, array $params = []) : void{
        $sender->sendMessage($this->translate($key, $params, $sender));
    }
}
