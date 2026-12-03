<!-- PROJECT BADGES -->
<div align="center">

![Version][version-badge]
[![Downloads][release-badge]][releases-url]
[![Stars][stars-badge]][stars-url]
[![License][license-badge]][license-url]

</div>


<!-- PROJECT LOGO -->
<br />
<div align="center">
  <img src="https://raw.githubusercontent.com/presentkim-pm/PhaseWorld/main/assets/icon.png" alt="Logo" width="80" height="80">
  <h3>PhaseWorld</h3>
  <p align="center">
    A high-performance virtual world instance loader for PocketMine-MP that makes instances without copying chunk files, and caches the templates in memory.

[Contact me][author-discord] · [Report a bug][issues-url] · [Request a feature][issues-url]

  </p>
</div>


<!-- ABOUT THE PROJECT -->

## 🚀 Key Features

* **No Chunk Copying**: Creates world instances without copying region files. The only disk work is one empty folder,
  and nothing is ever written into it.
* **Lazy Loading**: Templates are opened lazily and chunks are loaded on-demand, significantly reducing startup time and
  memory usage.
* **Instant Loading**: Instances load instantly because chunks are deep-cloned from memory/provider cache.
* **Volatile**: Changes in instances are **never** saved to disk. When an instance is unloaded or the server stops, all
  data is lost and the empty folder is automatically cleaned up.
* **Async Cleanup**: Stale instance folders are deleted asynchronously to prevent main thread lag.

## Requirements

* [axolotl-pm/PocketMine-MP](https://github.com/axolotl-pm/PocketMine-MP) `5.51` or higher (`plugin.yml` `api: [5.51.0]`),
  which uses BedrockProtocol `64.0.2` (Bedrock `1.26.60`, protocol 2225).
* PHP `8.4` or higher.
* Optional: the [CameraAPI](https://github.com/presentkim-pm/CameraAPI) `3.0` plugin adds a fade effect when teleporting.
* For the original [pmmp/PocketMine-MP](https://github.com/pmmp/PocketMine-MP) `5.44` or higher, use the
  [`legacy/pmmp-5.44`](https://github.com/presentkim-pm/PhaseWorld/tree/legacy/pmmp-5.44) branch.

## Downloads

Download `PhaseWorld.phar` from [GitHub Releases][releases-url]. The libraries it uses (`presentkim/closure-form-utils`,
`presentkim/config-reader`, `presentkim/libasynform`, `presentkim/libcommand`, `presentkim/libmultilingual`,
`presentkim/play-sound-utils`, `presentkim/toast-utils`, `sof3/await-generator`) and their dependencies are bundled
into the phar.

For development, `composer install` then `composer test` runs the PHPUnit tests and `composer analyse` runs PHPStan
(level 9 with the strict rules).

## 🛠 Installation & Usage

1. Put `PhaseWorld.phar` into your `plugins` folder.
2. Start the server. A `plugin_data/PhaseWorld/templates/` directory will be created.
3. Place your template world folders (e.g., `lobby_template`, `game_map`) inside `plugin_data/PhaseWorld/templates/`.
4. Restart the server or run `/phaseworld reload` once the copy is finished. PhaseWorld automatically loads all valid
   worlds in the `templates` directory into memory. To replace a template that is in use, close all of its instances
   first, then copy the files and reload.

Template names are the folder names in lowercase, and cannot contain `#`. Instances are named `template#id`, where the id
is 12 hexadecimal characters (e.g. `lobby#a1b2c3d4e5f6`).

### Commands

`/phaseworld` has the alias `/phase`.

* `/phaseworld list [template|instance]`: List the loaded templates and the active instances (both without an argument).
* `/phaseworld create [template]`: Create a new instance from a template and teleport to it. Without a template, a
  player gets a form to pick one. A player can be limited with `max-instances-per-player` and `create-cooldown`.
* `/phaseworld join [instance]`: Teleport to an instance (`template#id`). Without an instance, a form lists the others
  (not the one the player is in). A player who is in the instance already gets a message instead.
* `/phaseworld leave`: Leave the instance you are in without closing it. You go back to where you were before you moved
  into an instance, or to the spawn of the default world if that world is gone.
* `/phaseworld close [instance] [confirm]`: Close an instance and delete its folder. The players who moved in with
  `create` or `join` are told and moved out first, like `leave` does. Without an instance, a player closes the instance they are in. A player confirms it in a
  form (a warning sound when it opens, a dispose sound when the instance is closed). The console only gets the command
  to confirm it, and `/phaseworld close <instance> confirm` closes it at once, for the console and for players alike.
  There is no owner of an instance: whoever has the `close` permission can close any instance.
* `/phaseworld help`: List the sub commands you can use, with their usage and description.
* `/phaseworld reload [force]`: Bring the templates in line with `plugin_data/PhaseWorld/templates/`: new folders are
  loaded, templates that changed since they were opened and that have no open instances are opened again, and templates
  whose folder is gone are removed. A template counts as changed when its `level.dat` or a file in its `db/` or
  `region/` folder has another modification time or size, or a file was added or removed (the log files of LevelDB are
  ignored). With `force`, every template without open instances is opened again, for a change that this cannot see.
  Templates that did not change are left open, and templates with open instances are left as they are until the
  instances are closed. A template that fails to open again is removed and reported as skipped. Folders that start with
  a dot are ignored. The result lists the names in each group, and the folders it skipped (with the reason in the
  server log).

A player with no template or instance to pick gets a message instead of an empty form.

#### Permissions

`phaseworld.command` (default: op) allows every sub command. To open only some of them, give players the permission of
the sub command:

| Permission | Allows |
|---|---|
| `phaseworld.command` | Every sub command below |
| `phaseworld.command.list` | `/phaseworld list` |
| `phaseworld.command.create` | `/phaseworld create` |
| `phaseworld.command.join` | `/phaseworld join` |
| `phaseworld.command.leave` | `/phaseworld leave` |
| `phaseworld.command.close` | `/phaseworld close` |
| `phaseworld.command.reload` | `/phaseworld reload` |
| `phaseworld.command.help` | `/phaseworld help` |

The sub command permissions are op by default too, so nothing changes until you grant one.

Players who may create instances should also be allowed to leave them, so give `create` and `join` together with
`leave`. If you give `create` to players, also set `max-instances`, `max-instances-per-player`, `create-cooldown`,
`empty-instance-timeout` and `template-cache-max-chunks` in the config, because every instance stays in memory until it
is closed. `close` works on any instance, there is no owner, so keep it for staff.

The client auto-completes the sub commands, the template names and the instance names. This uses [libcommand](https://github.com/presentkim-pm/libcommand) `3.2`: It merges its overloads into the command list, so it works along with other command completion plugins.

#### Joining

When a player joins an instance with `/phaseworld create` or `/phaseworld join`, the camera fades out and stays dark until the chunk the player arrives in is sent
(`PlayerPostChunkSendEvent`), then the fade is released and the success sound plays (at once without CameraAPI). If the
chunk is never sent, the fade is released after `join-fade-max-wait` seconds.

The template name and id are shown as a toast in the top right corner of the screen
([toast-utils](https://github.com/presentkim-pm/toast-utils) `1.0`; the action bar when the server does not require the
toast pack), and the "Moved to instance" chat message is left out. With `toast: false` the title and the chat message
are shown instead.

#### Sounds and hints

Creating an instance plays a confirm sound, and a failed command plays an error sound. The first time a player joins an
instance, an action bar hint tells how to leave and where to find the commands (shown once per player, with
[play-sound-utils](https://github.com/presentkim-pm/play-sound-utils) `4.2`). When the toast is replaced by the action
bar, the hint shows up 70 ticks later so that it does not cover the arrival.

When `player-feedback-toggle` is on, each player can use `/feedbacksound [on|off|volume <0~1>]` to turn the sounds off
or set their volume, and the sounds follow it. The command is guarded by the permission
`playsoundutils.command.feedbacksound`, which everyone has by default.

### Configuration

`plugin_data/PhaseWorld/config.yml`, which is read when the server starts: restart the server after a change.

* `join-fade-max-wait` (default `3.0`): the longest time in seconds the camera fade of a join waits for the destination
  chunk, at most `30`. `0` releases the fade as soon as the fade-in is over.
* `toast` (default `true`): show the arrival in an instance as a toast instead of the title and the chat message. A toast
  needs the toast pack, which a server that requires its resource packs (`force_resources: true`) sends to everyone. On a
  server that does not, the toast falls back to the action bar.
* `feedback-sound` (default `true`): play the feedback sounds. `false` turns them all off.
* `player-feedback-toggle` (default `false`): register `/feedbacksound`, so that each player can turn the sounds off or
  lower them. The command is shared with the other plugins that use play-sound-utils.
* `first-use-hint` (default `true`): show the action bar hint the first time a player joins an instance. This is a switch
  for the operator, not a setting of each player, so it is on by default: the hint is shown once per player and then
  never again.
* `max-instances` (default `0`): the most instances open at once, `0` for no limit. Over it, creating an instance fails.
  Every registered instance counts, also one that another plugin loaded with `WorldManager::loadWorld()`.
* `max-instances-per-player` (default `0`): the most open instances that one player can have made with
  `/phaseworld create`, `0` for no limit. Closed instances do not count, and the count is kept for the player across
  rejoins until the server restarts. Only the command is limited: the console and `createInstance()` of the API are
  held by `max-instances` only.
* `create-cooldown` (default `0.0`): seconds a player has to wait after `/phaseworld create` before they can create
  another instance, at most `3600`, `0` for no wait. A failed create does not start the wait, and only the command is
  limited.
* `empty-instance-timeout` (default `0.0`): close an instance made with `/phaseworld create` that has had no players for
  this many seconds, `0` to never close one. Instances that other plugins make with the API are left to them. An instance nobody joined counts from its creation, and one that a player is moving into does not count as
  empty. A value above `0` is raised to `join-fade-max-wait` + 5 seconds (at least 10) with a warning; 30 seconds or
  more is a good choice.
* `template-cache-max-chunks` (default `0`): the most chunks that **each template** keeps in memory, `0` for no limit.
  Chunks that do not exist are remembered apart, up to 65536 even when this is `0`.
  The least recently used chunks are dropped over it and read from the template folder again when an instance needs
  them. A chunk takes roughly 50 to 150 KB, so a limit of `4096` keeps one template under about 400 MB. The limit is
  per template: with several templates the total is up to the limit times their number, and `0` suits small maps.

A value of the wrong type is replaced by the default, and a value out of range is set to the nearest limit. Both are
logged as a warning, and so is a key that is not known (with the closest known key, in case of a typo). The settings in
effect are logged in one line when the plugin is enabled.

### Languages

Messages follow each player's language (English and Korean are included), using
[libmultilingual](https://github.com/presentkim-pm/libmultilingual). Other languages fall back to English.

## 🧩 API for Developers

PhaseWorld provides a simple API to manage templates and instances programmatically.

### Main Class

Access the main instance:

```php
use kim\present\phaseworld\PhaseWorld;

$plugin = PhaseWorld::getInstance();
```

### Loading a Template

Templates are automatically loaded from the `templates` folder. You can also load one manually:

```php
// Load 'worlds/my_map' as template 'arena_1'
$success = $plugin->loadTemplate("arena_1", $plugin->getServer()->getDataPath() . "worlds/my_map");
```

### Creating an Instance

`createInstanceOrThrow()` returns the world of a new instance, and throws an `InstanceCreateException` that tells why it
could not be created. The template name is not case-sensitive.

```php
use kim\present\phaseworld\instance\InstanceCreateException;
use pocketmine\player\Player;

try {
    $world = $plugin->createInstanceOrThrow("arena_1");
    /** @var Player $player */
    $player->teleport($world->getSafeSpawn());
} catch (InstanceCreateException $e) {
    // TEMPLATE_NOT_FOUND, LIMIT_REACHED, CANCELLED, DIRECTORY_FAILED or LOAD_FAILED
    $reason = $e->getReason();
}
```

`createInstance()` is the same but returns the world name (e.g. `.phase_instance/arena_1#a1b2c3d4e5f6`), or `null` when it
fails.

### Closing and Cleaning Up

Instances are removed automatically when their world is unloaded and when the plugin is disabled or the server stops;
stale instance folders left by a crash are deleted on the next start, in one background task. Only folders named like an
instance are touched (the count of skipped folders is logged), and a folder that could not be deleted is tried again on
the next start. To close an instance yourself:

```php
// Unloads the world and deletes the instance folder. PocketMine moves the players in it to the default world, unless a
// pre-close hook moved them first
$plugin->closeInstance("arena_1#a1b2c3d4e5f6"); // false if there is no such instance or the unload was cancelled

// The world of an instance, or null
$world = $plugin->getInstanceWorld("arena_1#a1b2c3d4e5f6");
```

PhaseWorld only looks after the players who moved into the instance with `/phaseworld create` or `/phaseworld join`:
however the instance is closed, its own hook tells them and moves them back to where they were before. It does nothing
for the players your plugin moved into an instance, so they see only what your plugin shows them; without a hook of
yours PocketMine moves them to the default world when the world is unloaded.

To tell the players or move them away before the world is unloaded, add a hook of your own. It runs when an instance is
about to be unloaded, whoever does it (`closeInstance()`, the empty instance timer, the disabling of the plugin or
another plugin), after the `WorldUnloadEvent` and only if nobody cancelled it, while the players are still in the world.
The unload goes on after the hook, so what you tell the players is true. If a plugin unloads a world by force and
cancels the event on its own, the hook does not run, because nobody can tell that from a cancelled unload. Pass your
plugin as the second argument, and the hook is skipped and dropped once your plugin is disabled. Adding the same closure
object again is ignored. You can also remove it with `removeInstancePreCloseHook()` (the same closure object).

```php
use kim\present\phaseworld\instance\InstanceCloseReason;
use pocketmine\world\World;

$plugin->addInstancePreCloseHook(function(World $world, string $instanceName, InstanceCloseReason $reason) : void {
    // $reason is API, EMPTY_TIMEOUT, PLUGIN_DISABLE or EXTERNAL
}, $myPlugin);
```

### Methods

| Method | Returns |
|---|---|
| `getTemplate(string $name)` | The `TemplateData` of a template, or `null` |
| `getTemplateNames()` | The names of the loaded templates |
| `getInstances()` | Every instance, world name (with `.phase_instance/`) => template name |
| `getInstanceNames()` | The names (`template#id`, no prefix) of every instance |
| `getInstanceWorld(string $name)` | The world of an instance, or `null` |
| `getInstanceName(World $world)` | The name of the instance the world is, or `null` |
| `createInstance(string $template)` | The world name, or `null` |
| `createInstanceOrThrow(string $template)` | The `World`, or throws `InstanceCreateException` (prefer it: it tells why it failed) |
| `closeInstance(string $name[, InstanceCloseReason $reason])` | `true` if it was closed |
| `removeInstance(string $name)` | `true` if it was removed. A loaded instance is closed like `closeInstance()` does; only the leftovers of one without a world are deleted. A name that is not `template#id` of a made instance is ignored |
| `reloadTemplates([bool $force])` | A `ReloadResult` (loaded, refreshed, removed, keptInUse, skipped); `$force` opens every template without instances again |
| `loadTemplate(string $name, string $path)` | `true` if it was loaded |
| `loadTemplatesFromDirectory(string $dir)` | The number of the folders of the directory that were newly loaded as templates |
| `getPhaseConfig()` | The `PhaseWorldConfig` with the values of `config.yml` |
| `isToastEnabled()` | Whether `toast` is on in the config |
| `addInstancePreCloseHook(\Closure $hook[, Plugin $owner])` | `false` if the hook was added already. A hook with an owner is dropped when the owner is disabled |
| `removeInstancePreCloseHook(\Closure $hook)` | `true` if the hook was added |
| `getTemplates()` | Deprecated: use `getTemplateNames()` and `getTemplate()` |
| `PhaseWorld::cloneChunkData(ChunkData $source)` | Deprecated: use `TemplateData::cloneChunk()` |

`PhaseWorld::PHASE_INSTANCE_DIR` (`.phase_instance/`) is the prefix of the world name of an instance.

Methods that are marked `@internal` in the source are not listed and may change.

### Events

| Event | When | Cancellable |
|---|---|---|
| `PhaseWorldInstancePreCreateEvent` | Before the folder and the world of an instance are made; `getInstanceName()` is the name it is going to have | Yes, the creation fails with `CANCELLED`. A handler that throws counts as cancelling it |
| `PhaseWorldInstanceCreateEvent` | After an instance is created and registered | No. A handler that throws is logged and the creation still succeeds |
| `PhaseWorldInstanceCloseEvent` | When the world of an instance is unloaded and the instance is forgotten; `getReason()` tells why | No |

Use `PhaseWorldInstanceCreateEvent` to handle logic right after an instance is created (e.g. initializing a minigame):

```php
use kim\present\phaseworld\event\PhaseWorldInstanceCreateEvent;
use pocketmine\event\Listener;

class MyListener implements Listener {
    public function onPhaseCreate(PhaseWorldInstanceCreateEvent $event) : void {
        $world = $event->getWorld();
        $instanceName = $event->getInstanceName(); // template#id
        $templateName = $event->getTemplateName();

        // Initialize game logic for this world instance
    }
}
```

Make instances with `createInstanceOrThrow()` or `createInstance()`, which also call the create events. An instance world
that another plugin loads by hand is registered as an instance too (so it can be closed and its template is kept in use),
but it gets no create event.

## 📂 Directory Structure

* `plugin_data/PhaseWorld/templates/`: Place your original world files here.
* `worlds/.phase_instance/`: This is where active instances live. **Do not modify this manually.** Only folders named
  `template#id` are deleted at startup.

Another plugin that manages worlds (a multiworld plugin) may list the `.phase_instance` folders as worlds. Leave them
out of it, or it may load, save or teleport into an instance that PhaseWorld is about to delete.

## ⚠️ Limitations

* **Volatile Only**: Changes made in an instance are discarded when the world is unloaded.
* **Memory Usage**: Templates are cached in RAM, and every chunk that an instance reads is kept. A template can grow to
  about the size of its whole loaded chunk area in memory, so count the world sizes of all the templates you use. Set
  `template-cache-max-chunks` to put an upper limit on each template, at the cost of reading the dropped chunks from
  the disk again. That limit is only for the template cache: an instance keeps its own copy of every chunk it read, so
  the total is about the template caches plus the number of instances times the chunks one instance read. Estimate it
  with `max-instances`. Every chunk an instance loads is copied on the main thread, which costs time in proportion to
  the chunk's size.
* **Reload Detection**: `reload` compares the newest modification time, the size and the number of the files in the
  template folder (`level.dat`, `db/`, `region/`). A change that leaves them as they are is only seen with `reload force`.

## License

Distributed under the **LGPL 3.0**. See [LICENSE][license-url] for more information

-----

[author-discord]: https://discordapp.com/users/345772340279508993

[version-badge]: https://img.shields.io/github/v/release/presentkim-pm/PhaseWorld?display_name=tag&style=for-the-badge&label=VERSION

[release-badge]: https://img.shields.io/github/downloads/presentkim-pm/PhaseWorld/total?style=for-the-badge&label=GITHUB%20

[stars-badge]: https://img.shields.io/github/stars/presentkim-pm/PhaseWorld.svg?style=for-the-badge

[license-badge]: https://img.shields.io/github/license/presentkim-pm/PhaseWorld.svg?style=for-the-badge

[stars-url]: https://github.com/presentkim-pm/PhaseWorld/stargazers

[releases-url]: https://github.com/presentkim-pm/PhaseWorld/releases

[issues-url]: https://github.com/presentkim-pm/PhaseWorld/issues

[license-url]: https://github.com/presentkim-pm/PhaseWorld/blob/main/LICENSE
