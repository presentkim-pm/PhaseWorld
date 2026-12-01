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

use kim\present\phaseworld\PhaseWorld;
use pocketmine\event\EventPriority;
use pocketmine\event\server\DataPacketSendEvent;
use pocketmine\network\mcpe\NetworkBroadcastUtils;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\AvailableCommandsPacket;
use pocketmine\network\mcpe\protocol\serializer\AvailableCommandsPacketAssembler;
use pocketmine\network\mcpe\protocol\serializer\AvailableCommandsPacketDisassembler;
use pocketmine\network\mcpe\protocol\types\command\CommandHardEnum;
use pocketmine\network\mcpe\protocol\types\command\CommandOverload;
use pocketmine\network\mcpe\protocol\types\command\CommandParameter;
use pocketmine\network\mcpe\protocol\types\command\CommandSoftEnum;
use pocketmine\network\mcpe\protocol\UpdateSoftEnumPacket;

/**
 * Lets the client auto-complete the sub commands, the template names and the instance names of `/phaseworld`.
 *
 * PocketMine-MP sends every command with a single raw text parameter, so the overloads of the command are replaced
 * in the AvailableCommandsPacket. The template and instance names are soft enums that are updated while playing.
 */
final class PhaseWorldCommandCompleter{
    public const TEMPLATE_ENUM = "PhaseWorldTemplate";
    public const INSTANCE_ENUM = "PhaseWorldInstance";

    public function __construct(
        private readonly PhaseWorld $plugin,
        private readonly PhaseWorldCommand $command
    ){
        $plugin->getServer()->getPluginManager()->registerEvent(
            DataPacketSendEvent::class,
            $this->onDataPacketSend(...),
            EventPriority::NORMAL,
            $plugin
        );
    }

    private function onDataPacketSend(DataPacketSendEvent $event) : void{
        $packets = $event->getPackets();
        $changed = false;
        foreach($packets as $index => $packet){
            if($packet instanceof AvailableCommandsPacket){
                $packets[$index] = $this->rewrite($packet, $event->getTargets());
                $changed = true;
            }
        }
        if($changed){
            $event->setPackets($packets);
        }
    }

    /** @param NetworkSession[] $targets */
    private function rewrite(AvailableCommandsPacket $packet, array $targets) : AvailableCommandsPacket{
        $data = AvailableCommandsPacketDisassembler::disassemble($packet);

        // The packet is sent to each player on its own, the description follows that player's language
        $player = count($targets) === 1 ? reset($targets)->getPlayer() : null;

        $found = false;
        $commandData = $data->commandData;
        foreach($commandData as $command){
            if($command->getName() === strtolower($this->command->getLabel())){
                $command->description = $this->plugin->translate("phaseworld.command.description", [], $player);
                $command->overloads = $this->createOverloads();
                $found = true;
            }
        }
        if(!$found){
            return $packet; // The player has no permission for the command
        }

        return AvailableCommandsPacketAssembler::assemble(
            $commandData,
            $data->unusedHardEnums,
            $data->unusedSoftEnums
        );
    }

    /** @return CommandOverload[] */
    private function createOverloads() : array{
        $templates = $this->createTemplateEnum();
        $instances = $this->createInstanceEnum();
        return [
            self::overload(
                self::keyword("list"),
                CommandParameter::enum(
                    "type",
                    new CommandHardEnum("PhaseWorldListType", ["template", "instance"]),
                    0,
                    true
                )
            ),
            self::overload(self::keyword("create"), CommandParameter::softEnum("template", $templates, 0, true)),
            self::overload(self::keyword("join"), CommandParameter::softEnum("instance", $instances, 0, true)),
            self::overload(self::keyword("close"), CommandParameter::softEnum("instance", $instances, 0, true)),
            self::overload(self::keyword("reload"))
        ];
    }

    /** Sends the current template and instance names to every player, call it whenever one of them changes */
    public function syncNames() : void{
        $players = $this->plugin->getServer()->getOnlinePlayers();
        if($players === []){
            return;
        }

        NetworkBroadcastUtils::broadcastPackets($players, [
            self::createUpdatePacket($this->createTemplateEnum()),
            self::createUpdatePacket($this->createInstanceEnum())
        ]);
    }

    private function createTemplateEnum() : CommandSoftEnum{
        // Numeric template names become integer array keys
        $templateNames = array_map(strval(...), array_keys($this->plugin->getTemplates()));
        return new CommandSoftEnum(self::TEMPLATE_ENUM, $templateNames);
    }

    private function createInstanceEnum() : CommandSoftEnum{
        return new CommandSoftEnum(self::INSTANCE_ENUM, $this->plugin->getInstanceNames());
    }

    private static function createUpdatePacket(CommandSoftEnum $enum) : UpdateSoftEnumPacket{
        return UpdateSoftEnumPacket::create($enum->getName(), $enum->getValues(), UpdateSoftEnumPacket::TYPE_SET);
    }

    /** A parameter that only accepts the given word, used for the sub command names */
    private static function keyword(string $name) : CommandParameter{
        return CommandParameter::enum(
            $name,
            new CommandHardEnum("PhaseWorld" . ucfirst($name), [$name]),
            CommandParameter::FLAG_FORCE_COLLAPSE_ENUM
        );
    }

    private static function overload(CommandParameter ...$parameters) : CommandOverload{
        return new CommandOverload(chaining: false, parameters: $parameters);
    }
}
