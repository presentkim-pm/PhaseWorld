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

use kim\present\lib\command\BaseCommand;
use kim\present\lib\command\config\CommandConfigData;
use kim\present\lib\command\enum\Enum;
use kim\present\lib\command\enum\EnumFactory;
use kim\present\lib\command\overload\NamedOverload;
use kim\present\lib\command\overload\Overload;
use kim\present\lib\command\parameter\additions\ConstParameter;
use kim\present\lib\command\parameter\defaults\StringParameter;
use kim\present\lib\command\translator\ClosureMessageTranslator;
use kim\present\libasynform\SimpleForm;
use kim\present\phaseworld\camera\JoinFadeTracker;
use kim\present\phaseworld\instance\InstanceCloseReason;
use kim\present\phaseworld\instance\InstanceCreateException;
use kim\present\phaseworld\PhaseWorld;
use kim\present\utils\closureform\BaseConfirmForm;
use kim\present\utils\playsound\FeedbackSounds;
use kim\present\utils\playsound\PlaySound;
use kim\present\utils\toast\Toast;
use pocketmine\command\CommandSender;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\form\FormValidationException;
use pocketmine\permission\Permission;
use pocketmine\permission\PermissionManager;
use pocketmine\player\Player;
use pocketmine\scheduler\ClosureTask;
use pocketmine\world\Position;
use pocketmine\world\World;
use SOFe\AwaitGenerator\Await;

final class PhaseWorldCommand extends BaseCommand{
    public const PERMISSION = "phaseworld.command";

    public const TEMPLATE_ENUM = "phaseworld.template";
    public const INSTANCE_ENUM = "phaseworld.instance";
    public const LIST_TYPE_ENUM = "phaseworld.listType";

    private const CONFIRM = "confirm";
    private const FORCE = "force";

    /** The icon of the join toast, a texture of the vanilla resource pack */
    private const TOAST_ICON = "textures/items/ender_pearl";

    /** Translation keys of the names that the usage shows instead of the parameter names */
    private const TEMPLATE_DISPLAY_NAME = "phaseworld.parameter.template";
    private const INSTANCE_DISPLAY_NAME = "phaseworld.parameter.instance";
    private const LIST_TYPE_DISPLAY_NAME = "phaseworld.parameter.type";

    private readonly Enum $templateEnum;
    private readonly Enum $instanceEnum;

    /** @var \WeakMap<Player, Position> Where each player was before they moved into an instance */
    private \WeakMap $returnPoints;

    /**
     * @var \WeakMap<Player, string> The folder name of the instance each player last moved into with this command. Only
     *                               they get the notice when it closes: the players other plugins move into instances
     *                               are left to those plugins.
     */
    private \WeakMap $joinedInstances;

    /** Who is closing an instance with the command right now, they know already, so they get no notice */
    private ?Player $closer = null;

    private readonly CreateLimiter $createLimiter;

    public function __construct(
        private readonly PhaseWorld $plugin,
        private readonly JoinFadeTracker $joinFadeTracker
    ){
        $this->returnPoints = new \WeakMap();
        $this->joinedInstances = new \WeakMap();
        $config = $plugin->getPhaseConfig();
        $this->createLimiter = new CreateLimiter($config->maxInstancesPerPlayer, $config->createCooldown);
        parent::__construct(
            "phaseworld",
            $plugin,
            new CommandConfigData("phaseworld", [
                "name" => "phaseworld",
                "permission" => "op",
                "aliases" => ["phase"]
            ]),
            new ClosureMessageTranslator(
                static function(string $id, array $params, ?CommandSender $sender) use ($plugin) : ?string{
                    $translated = $plugin->translate($id, $params, $sender);
                    return $translated === $id ? null : $translated; // null falls back to the English default
                }
            )
        );
        // Keeps the permission and the `phaseworld.command` of plugin.yml, instead of `phaseworld.cmd`
        $this->mainPermission = self::PERMISSION;
        $this->setPermission(self::PERMISSION);

        $factory = EnumFactory::getInstance();
        $this->templateEnum = $factory->set(self::TEMPLATE_ENUM, $this->getTemplateValues(), true);
        $this->instanceEnum = $factory->set(self::INSTANCE_ENUM, $this->getInstanceValues(), true);
        $listTypeEnum = $factory->set(self::LIST_TYPE_ENUM, ["template" => "template", "instance" => "instance"]);

        // /phaseworld list [template|instance]
        $this->addOverload((new NamedOverload($this, "list"))
            ->addParameter((new StringParameter("type", true))->setEnum($listTypeEnum)->setDisplayName(self::LIST_TYPE_DISPLAY_NAME))
            ->setHandler($this->executeList(...))
        );
        // /phaseworld create [template]
        $this->addOverload((new NamedOverload($this, "create"))
            ->addParameter((new StringParameter("template", true))->setEnum($this->templateEnum)->setDisplayName(self::TEMPLATE_DISPLAY_NAME))
            ->setHandler($this->executeCreate(...))
        );
        // /phaseworld join [instance]
        $this->addOverload((new NamedOverload($this, "join"))
            ->addParameter((new StringParameter("instance", true))->setEnum($this->instanceEnum)->setDisplayName(self::INSTANCE_DISPLAY_NAME))
            ->setHandler($this->executeJoin(...))
        );
        // /phaseworld leave
        $this->addOverload((new NamedOverload($this, "leave"))
            ->setHandler($this->executeLeave(...))
        );
        // /phaseworld close [instance] [confirm]
        $this->addOverload((new NamedOverload($this, "close"))
            ->addParameter((new StringParameter("instance", true))->setEnum($this->instanceEnum)->setDisplayName(self::INSTANCE_DISPLAY_NAME))
            ->addParameter((new ConstParameter(self::CONFIRM))->setOptional(true))
            ->setHandler($this->executeClose(...))
        );
        // /phaseworld reload [force]
        $this->addOverload((new NamedOverload($this, "reload"))
            ->addParameter((new ConstParameter(self::FORCE))->setOptional(true))
            ->setHandler($this->executeReload(...))
        );
        $this->enableHelp();

        // Whoever has the permission of one sub command may run the command, the overloads check the rest
        $permissions = [self::PERMISSION];
        foreach($this->getOverloads() as $overload){
            if($overload instanceof NamedOverload){
                $permissions[] = $overload->getPermission();
            }
        }
        $this->setPermissions($permissions);
    }

    /**
     * The permissions of the sub commands are children of `phaseworld.command`, so that whoever has the permission of
     * the command can use every sub command like before. PocketMine no longer reads `children` from plugin.yml, so they
     * are added here.
     */
    public function recalculatePermission(string $permissionName, string $default) : void{
        if(!str_starts_with($permissionName, self::PERMISSION . ".")){
            // The `phaseworld.cmd` that the base command sets before the constructor switches to `phaseworld.command`:
            // it has to exist, or setting it throws
            parent::recalculatePermission($permissionName, $default);
            return;
        }

        $manager = PermissionManager::getInstance();
        if($manager->getPermission($permissionName) === null){
            $manager->addPermission(new Permission($permissionName));
        }
        $manager->getPermission(self::PERMISSION)?->addChild($permissionName, true);
    }

    /**
     * Tells the players who moved into the instance with this command that it is closing and moves them out first, like
     * /phaseworld leave does. When the plugin is disabled they are only told: the server moves them while it unloads the
     * world. Players that another plugin moved in get nothing from here, that plugin decides what they see.
     */
    public function onInstanceClosing(World $world, string $instanceName, InstanceCloseReason $reason) : void{
        $folderName = $world->getFolderName();
        $this->createLimiter->forget($folderName);
        $disabling = $reason === InstanceCloseReason::PLUGIN_DISABLE;
        foreach($world->getPlayers() as $player){
            if(($this->joinedInstances[$player] ?? null) !== $folderName){
                continue;
            }
            unset($this->joinedInstances[$player]);
            $key = ClosingNotice::keyFor(
                $disabling,
                $player === $this->closer,
                fn() : bool => $this->leaveInstance($player, static function(Player $player, bool $arrived) : void{})
            );
            if($key !== null){
                $this->sendMessage($player, $key, [$instanceName]);
            }
        }
    }

    public function onPlayerQuit(PlayerQuitEvent $event) : void{
        $this->createLimiter->forgetExpired($event->getPlayer()->getUniqueId()->toString(), microtime(true));
    }

    /** Updates the template and instance names the clients complete, call it whenever one of them changes */
    public function syncNames() : void{
        $this->templateEnum->setAll($this->getTemplateValues());
        $this->instanceEnum->setAll($this->getInstanceValues());
    }

    /** @return array<string, string> */
    private function getTemplateValues() : array{
        $names = $this->plugin->getTemplateNames();
        return array_combine($names, $names);
    }

    /** @return array<string, string> */
    private function getInstanceValues() : array{
        $names = $this->plugin->getInstanceNames();
        return array_combine($names, $names);
    }

    /** @param array<int|string, mixed> $args */
    private static function stringArg(array $args, string $key) : string{
        $value = $args[$key] ?? "";
        return is_string($value) ? $value : "";
    }

    /** @param array<int|string, mixed> $args */
    private function executeList(CommandSender $sender, array $args, Overload $overload) : bool{
        $type = strtolower(self::stringArg($args, "type"));
        // The type is one of the fixed words of the enum, so its usage is not translated
        if(!in_array($type, ["", "template", "instance"], true)){
            $this->sendFailure($sender, "phaseworld.command.list.usage", [$this->getName()]);
            return true;
        }

        if($type !== "instance"){
            $templateNames = $this->plugin->getTemplateNames();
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
            // Only a player who may join is told how
            if(count($instanceNames) > 0 && $sender instanceof Player && $sender->hasPermission(self::PERMISSION . ".join")){
                $this->sendMessage($sender, "phaseworld.command.list.joinHint", [$this->getName()]);
            }
        }
        return true;
    }

    /** @param array<int|string, mixed> $args */
    private function executeCreate(CommandSender $sender, array $args, Overload $overload) : bool{
        $name = self::stringArg($args, "template");
        if($name === ""){
            if($sender instanceof Player){
                // The limits are checked before the form is opened, not after the player chose
                if(!$this->checkCreateLimits($sender, $sender->getUniqueId()->toString())){
                    return true;
                }
                $this->sendTemplateListForm($sender);
            }else{
                $this->sendFailure($sender, "phaseworld.command.create.usage", [$this->getName()]);
            }
            return true;
        }

        $this->createInstance($sender, $name);
        return true;
    }

    /** @param array<int|string, mixed> $args */
    private function executeJoin(CommandSender $sender, array $args, Overload $overload) : bool{
        if(!$sender instanceof Player){
            $this->sendMessage($sender, "commands.generic.onlyPlayer");
            return true;
        }

        $name = self::stringArg($args, "instance");
        if($name === ""){
            $this->sendInstanceListForm($sender);
            return true;
        }

        $world = $this->plugin->getInstanceWorld($name);
        if($world === null){
            $this->sendFailure($sender, "phaseworld.command.instance.notFound", [$name]);
            return true;
        }

        $this->teleportToInstance($sender, $world);
        return true;
    }

    /** @param array<int|string, mixed> $args */
    private function executeLeave(CommandSender $sender, array $args, Overload $overload) : bool{
        if(!$sender instanceof Player){
            $this->sendMessage($sender, "commands.generic.onlyPlayer");
            return true;
        }

        $instanceName = $this->plugin->getInstanceName($sender->getWorld());
        if($instanceName === null){
            $this->sendFailure($sender, "phaseworld.command.leave.notInInstance");
            return true;
        }

        $started = $this->leaveInstance($sender, function(Player $player, bool $arrived) use ($instanceName) : void{
            if($arrived){
                $this->sendMessage($player, "phaseworld.command.leave.success", [$instanceName]);
                $this->playSound($player, FeedbackSounds::success());
            }
        });
        // $arrived is false when the player was moved somewhere else before the fade ended: nothing is said then, the
        // other move has its own feedback
        if(!$started){
            $this->sendFailure($sender, "phaseworld.command.leave.failed");
        }
        return true;
    }

    /**
     * Moves the player out of the instance, to where they were before they moved into an instance, or to the safe spawn
     * of the default world when that world is gone
     *
     * @param \Closure(Player, bool) : void $onArrived
     *
     * @return bool false if there is no world to move to, or another plugin cancelled the teleport
     */
    private function leaveInstance(Player $player, \Closure $onArrived) : bool{
        $returnPoint = $this->returnPoints[$player] ?? null;

        // The return point is dropped once the move is started, so it is still there when there is no world to move to
        if($returnPoint !== null && $returnPoint->isValid() && $this->plugin->getInstanceName($returnPoint->getWorld()) === null){
            if(!$this->joinFadeTracker->teleport($player, $returnPoint->getWorld(), $onArrived, $returnPoint)){
                return false; // cancelled by another plugin, the return point is kept for the next try
            }
            unset($this->returnPoints[$player], $this->joinedInstances[$player]);
            return true;
        }

        $default = $this->plugin->getServer()->getWorldManager()->getDefaultWorld();
        if($default === null){
            return false; // the server has no world to move to, the player stays
        }
        if(!$this->joinFadeTracker->teleport($player, $default, $onArrived)){
            return false;
        }
        unset($this->returnPoints[$player], $this->joinedInstances[$player]);
        return true;
    }

    /** @param array<int|string, mixed> $args */
    private function executeClose(CommandSender $sender, array $args, Overload $overload) : bool{
        $instanceName = self::stringArg($args, "instance");
        if($instanceName === ""){
            // Without a name, a player closes the instance they are in
            $world = $sender instanceof Player ? $sender->getWorld() : null;
            if($world === null || $this->plugin->getInstanceWorld($world->getFolderName()) !== $world){
                $this->sendFailure(
                    $sender,
                    $sender instanceof Player ? "phaseworld.command.close.notInInstance" : "phaseworld.command.close.usage",
                    [$this->getName()]
                );
                return true;
            }
            $instanceName = basename($world->getFolderName());
        }

        $instanceName = basename($instanceName);
        $instanceWorld = $this->plugin->getInstanceWorld($instanceName);
        if($instanceWorld === null){
            $this->sendFailure($sender, "phaseworld.command.instance.notFound", [$instanceName]);
            return true;
        }

        if(isset($args[self::CONFIRM])){
            $this->closeInstance($sender, $instanceName);
        }elseif($sender instanceof Player){
            $this->openCloseForm($sender, $instanceName);
        }else{
            $this->sendMessage($sender, "phaseworld.command.close.console", [
                $instanceName,
                $overload->getBaseCommand()->getName(),
                count($instanceWorld->getPlayers())
            ]);
        }
        return true;
    }

    /** Closing deletes the instance and moves the players in it away, so a player confirms it with a form */
    private function openCloseForm(Player $player, string $instanceName) : void{
        $world = $this->plugin->getInstanceWorld($instanceName);
        $players = $world === null ? 0 : count($world->getPlayers());
        $player->sendForm(BaseConfirmForm::create(
            $this->getMessage("phaseworld.form.close.title", [], $player),
            $this->getMessage("phaseworld.form.close.content", [$instanceName, $players], $player),
            $this->getMessage("phaseworld.form.close.yes", [], $player),
            $this->getMessage("phaseworld.form.close.no", [], $player),
            onConfirm: function(Player $player) use ($instanceName) : void{
                // The instance may have been closed while the form was open
                if($this->plugin->getInstanceWorld($instanceName) === null){
                    $this->sendFailure($player, "phaseworld.command.instance.notFound", [$instanceName]);
                    return;
                }
                $this->closeInstance($player, $instanceName);
            },
            dangerous: true
        ));
        $this->playSound($player, FeedbackSounds::warn());
    }

    private function closeInstance(CommandSender $sender, string $instanceName) : void{
        $this->closer = $sender instanceof Player ? $sender : null;
        try{
            $closed = $this->plugin->closeInstance($instanceName);
        }finally{
            $this->closer = null;
        }
        if($closed){
            $this->sendMessage($sender, "phaseworld.command.close.success", [$instanceName]);
            if($sender instanceof Player){
                $this->playSound($sender, FeedbackSounds::dispose());
            }
        }else{
            $this->sendFailure($sender, "phaseworld.command.close.failed", [$instanceName]);
        }
    }

    /** @param array<int|string, mixed> $args */
    private function executeReload(CommandSender $sender, array $args, Overload $overload) : bool{
        $result = $this->plugin->reloadTemplates(isset($args[self::FORCE]));
        if($result->unreadable){
            $this->sendFailure($sender, "phaseworld.command.reload.unreadable");
            return true;
        }
        $lines = [
            "loaded" => $result->loaded,
            "refreshed" => $result->refreshed,
            "removed" => $result->removed,
            "keptInUse" => $result->keptInUse,
            "skipped" => $result->skipped
        ];

        $reported = false;
        foreach($lines as $key => $names){
            if(count($names) === 0){
                continue;
            }
            $reported = true;
            $this->sendMessage($sender, "phaseworld.command.reload.$key", [count($names), implode(", ", $names), $this->getName()]);
        }
        if(!$reported){
            $this->sendMessage($sender, "phaseworld.command.reload.unchanged");
        }
        if($sender instanceof Player){
            $this->playSound($sender, count($result->skipped) > 0 ? FeedbackSounds::error() : FeedbackSounds::success());
        }
        return true;
    }

    /** Creates an instance of the template, and moves the sender into it if it is a player */
    private function createInstance(CommandSender $sender, string $templateName) : void{
        $playerKey = $sender instanceof Player ? $sender->getUniqueId()->toString() : null;
        // The limits of a player apply to the command only, the console and the API are not held by them
        if($sender instanceof Player && $playerKey !== null && !$this->checkCreateLimits($sender, $playerKey)){
            return;
        }

        try{
            $world = $this->plugin->createInstanceOrThrow($templateName);
        }catch(InstanceCreateException $e){
            $this->sendCreateFailure($sender, $e);
            return;
        }

        // Only the instances made with the command are closed by empty-instance-timeout
        $this->plugin->closeInstanceWhenEmpty(basename($world->getFolderName()));

        if($sender instanceof Player){
            if($playerKey !== null){
                $this->createLimiter->record($playerKey, $world->getFolderName(), microtime(true));
            }
            // The player is moved in at once, and the arrival says which instance it is
            $this->playSound($sender, FeedbackSounds::confirm());
            $this->teleportToInstance($sender, $world, true);
        }else{
            $this->sendMessage($sender, "phaseworld.command.create.success", [basename($world->getFolderName())]);
        }
    }

    /** Whether the player may create an instance now, the reason is told to them if not */
    private function checkCreateLimits(Player $player, string $playerKey) : bool{
        if(!$this->createLimiter->isActive()){
            return true;
        }

        $instances = $this->plugin->getInstances();
        $blocked = $this->createLimiter->check(
            $playerKey,
            static fn(string $worldName) : bool => isset($instances[$worldName]),
            microtime(true)
        );
        if($blocked === CreateLimiter::OVER_LIMIT){
            $this->sendFailure($player, "phaseworld.command.create.failed.playerLimit", [
                $this->plugin->getPhaseConfig()->maxInstancesPerPlayer,
                $this->getName()
            ]);
        }elseif($blocked === CreateLimiter::COOLDOWN){
            $wait = $this->createLimiter->getWait($playerKey, microtime(true));
            $this->sendFailure($player, "phaseworld.command.create.failed.cooldown", [(int) ceil($wait)]);
        }
        return $blocked === null;
    }

    /** Tells why the instance could not be created, the details of the folder and load failures are in the log */
    private function sendCreateFailure(CommandSender $sender, InstanceCreateException $e) : void{
        $templateName = $e->getTemplateName();
        switch($e->getReason()){
            case InstanceCreateException::TEMPLATE_NOT_FOUND:
                $this->sendFailure($sender, "phaseworld.command.create.notFound", [$templateName]);
                break;
            case InstanceCreateException::LIMIT_REACHED:
                $this->sendFailure($sender, "phaseworld.command.create.failed.limit", [
                    $this->plugin->getPhaseConfig()->maxInstances
                ]);
                break;
            case InstanceCreateException::CANCELLED:
                $this->sendFailure($sender, "phaseworld.command.create.failed.cancelled", [$templateName]);
                break;
            case InstanceCreateException::DIRECTORY_FAILED:
                $this->plugin->getLogger()->warning($e->getMessage());
                $this->sendFailure($sender, "phaseworld.command.create.failed.directory", [$templateName]);
                break;
            default:
                $this->plugin->getLogger()->warning($e->getMessage());
                $this->sendFailure($sender, "phaseworld.command.create.failed.load", [$templateName]);
        }
    }

    public function sendTemplateListForm(Player $player) : void{
        $templateNames = $this->plugin->getTemplateNames();
        if(count($templateNames) === 0){
            $folder = str_replace($this->plugin->getServer()->getDataPath(), "", $this->plugin->getDataFolder());
            $this->sendFailure($player, "phaseworld.form.create.empty", [$folder . "templates", $this->getName()]);
            return;
        }

        Await::f2c(function() use ($player, $templateNames){
            $form = SimpleForm::create(
                $this->getMessage("phaseworld.form.create.title", [], $player),
                $this->getMessage("phaseworld.form.create.content", [], $player)
            );
            foreach($templateNames as $name){
                $form->addButton($name);
            }

            $response = yield from $form->send($player);
            if(is_int($response) && isset($templateNames[$response])){
                $this->createInstance($player, $templateNames[$response]);
            }
        }, null, [FormValidationException::class => static function() : void{}]);
    }

    public function sendInstanceListForm(Player $player) : void{
        // The instance the player is in is not a place to move to
        $current = $this->plugin->getInstanceName($player->getWorld());
        $all = $this->plugin->getInstanceNames();
        $instanceNames = array_values(array_filter($all, static fn(string $name) : bool => $name !== $current));
        if(count($instanceNames) === 0){
            $this->sendFailure(
                $player,
                count($all) === 0 ? "phaseworld.form.join.empty" : "phaseworld.form.join.onlyHere",
                [$this->getName()]
            );
            return;
        }

        Await::f2c(function() use ($player, $instanceNames){

            $form = SimpleForm::create(
                $this->getMessage("phaseworld.form.join.title", [], $player),
                $this->getMessage("phaseworld.form.join.content", [], $player)
            );
            foreach($instanceNames as $name){
                $players = count($this->plugin->getInstanceWorld($name)?->getPlayers() ?? []);
                $form->addButton($this->getMessage("phaseworld.form.join.button", [$name, $players], $player));
            }

            $response = yield from $form->send($player);
            if(is_int($response) && isset($instanceNames[$response])){
                // The instance may have been closed while the form was open
                $world = $this->plugin->getInstanceWorld($instanceNames[$response]);
                if($world === null){
                    $this->sendFailure($player, "phaseworld.command.instance.notFound", [$instanceNames[$response]]);
                    return;
                }
                $this->teleportToInstance($player, $world);
            }
        }, null, [FormValidationException::class => static function() : void{}]);
    }

    /**
     * Teleports the player to the given world's safe spawn behind a camera fade, and shows the instance name with a
     * sound when the fade is released: when the chunk the player arrives in is sent (at once without CameraAPI).
     *
     * @param bool $created Whether the instance was just created for the player, so that they are told it is still
     *                      there when another plugin cancels the teleport
     */
    private function teleportToInstance(Player $player, World $world, bool $created = false) : void{
        $instanceName = basename($world->getFolderName());
        if($player->getWorld() === $world){
            $this->sendFailure($player, "phaseworld.command.join.already", [$instanceName]);
            return;
        }

        // The place to come back to is where the player was before the first instance, not the previous instance
        $from = $this->plugin->getInstanceName($player->getWorld()) === null ? $player->getPosition() : null;
        $teleported = $this->joinFadeTracker->teleport(
            $player,
            $world,
            function(Player $player, bool $arrived) use ($instanceName) : void{
                if($arrived){
                    $this->sendJoinFeedback($player, $instanceName);
                }
            }
        );
        if(!$teleported){
            // The instance stays open (an empty one is closed by its timer), so the player can try again
            $this->sendFailure(
                $player,
                $created ? "phaseworld.command.create.joinFailed" : "phaseworld.command.join.failed",
                [$instanceName, $this->getName()]
            );
            return;
        }
        if($from !== null){
            $this->returnPoints[$player] = $from;
        }
        $this->joinedInstances[$player] = $world->getFolderName();
    }

    /**
     * Shows the template name and the instance id with the success sound: as a toast, or as a title and a chat message
     * when the toast is off in the config
     */
    private function sendJoinFeedback(Player $player, string $instanceName) : void{
        $separator = strrpos($instanceName, "#");
        $templateName = $separator === false ? $instanceName : substr($instanceName, 0, $separator);
        $instanceId = $separator === false ? "" : substr($instanceName, $separator + 1);
        // An instance without an id (made by another plugin) is shown by its whole name
        $named = $instanceId === "";
        $toastBody = $this->getMessage($named ? "phaseworld.toast.join.bodyNamed" : "phaseworld.toast.join.body", [$named ? $instanceName : $instanceId], $player);
        $subtitle = $this->getMessage($named ? "phaseworld.feedback.join.subtitleNamed" : "phaseworld.feedback.join.subtitle", [$named ? $instanceName : $instanceId], $player);
        if($this->plugin->isToastEnabled()){
            Toast::send($player, $templateName, $toastBody, self::TOAST_ICON);
            // The action bar fallback of the toast would hide the hint (and the hint the toast), so the hint waits
            $hintDelay = Toast::isToastEnabled() ? 0 : 70;
        }else{
            $this->sendMessage($player, "phaseworld.command.join.success", [$instanceName]);
            $player->sendTitle($templateName, $subtitle, 10, 30, 10);
            $hintDelay = 0;
        }
        $this->playSound($player, FeedbackSounds::success());
        if($hintDelay === 0){
            $this->showJoinHint($player);
            return;
        }
        $this->plugin->getScheduler()->scheduleDelayedTask(new ClosureTask(function() use ($player) : void{
            if($player->isOnline()){
                $this->showJoinHint($player);
            }
        }), $hintDelay);
    }

    /** Shows the join hint, which only mentions the subcommands that the player may use (nothing if there is none) */
    private function showJoinHint(Player $player) : void{
        $leave = $player->hasPermission(self::PERMISSION . ".leave");
        $help = $player->hasPermission(self::PERMISSION . ".help");
        $key = match(true){
            $leave && $help => "phaseworld.hint.join",
            $leave => "phaseworld.hint.join.leave",
            $help => "phaseworld.hint.join.help",
            default => null
        };
        if($key !== null){
            $this->plugin->showFirstUseHint($player, "join", $key, [$this->getName()]);
        }
    }

    /** Plays the feedback sound, unless `feedback-sound` is off in the config */
    private function playSound(Player $player, PlaySound $sound) : void{
        if($this->plugin->getPhaseConfig()->feedbackSound){
            $sound->send($player);
        }
    }

    /**
     * Sends the message, with the error sound to a player
     *
     * @param array<int, float|int|string> $params
     */
    private function sendFailure(CommandSender $sender, string $key, array $params = []) : void{
        $this->sendMessage($sender, $key, $params);
        if($sender instanceof Player){
            $this->playSound($sender, FeedbackSounds::error());
        }
    }
}
