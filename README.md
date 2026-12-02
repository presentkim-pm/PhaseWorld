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
    An plugin that high-performance virtual world instance loader with zero chunk file IO instantiation and memory caching.

[Contact to me][author-discord] · [Report a bug][issues-url] · [Request a feature][issues-url]

  </p>
</div>


<!-- ABOUT THE PROJECT -->

## 🚀 Key Features

* **Zero-IO Instantiation**: Creates world instances without copying region files. Only a lightweight dummy folder is
  created.
* **Lazy Loading**: Templates are opened lazily and chunks are loaded on-demand, significantly reducing startup time and
  memory usage.
* **Instant Loading**: Instances load instantly because chunks are deep-cloned from memory/provider cache.
* **Volatile**: Changes in instances are **never** saved to disk. When an instance is unloaded or the server stops, all
  data is lost and the dummy folder is automatically cleaned up.
* **Async Cleanup**: Stale instance folders are deleted asynchronously to prevent main thread lag.

## Requirements

* [axolotl-pm/PocketMine-MP](https://github.com/axolotl-pm/PocketMine-MP) `5.51` or higher (`plugin.yml` `api: [5.51.0]`),
  which uses BedrockProtocol 64 (Bedrock `1.26.60`).
* PHP `8.4` or higher.
* Optional: the [CameraAPI](https://github.com/presentkim-pm/CameraAPI) `2.0` plugin adds a fade effect when teleporting.
* The version for the original [pmmp/PocketMine-MP](https://github.com/pmmp/PocketMine-MP) `5.42`+ is kept on the
  [`legacy/pmmp-5.44`](https://github.com/presentkim-pm/PhaseWorld/tree/legacy/pmmp-5.44) branch.

## Downloads

Download `PhaseWorld.phar` from [Github Releases][releases-url]. The libraries it uses (`presentkim/closure-form-utils`,
`presentkim/libasynform`, `presentkim/libcommand`, `presentkim/libmultilingual`, `presentkim/play-sound-utils`, `sof3/await-generator`) are bundled into the phar.

For development, `composer install` then `composer test` runs the PHPUnit tests.

## 🛠 Installation & Usage

1. Put `PhaseWorld.phar` into your `plugins` folder.
2. Start the server. A `plugin_data/PhaseWorld/templates/` directory will be created.
3. Place your template world folders (e.g., `lobby_template`, `game_map`) inside `plugin_data/PhaseWorld/templates/`.
4. Restart the server or run `/phaseworld reload`. PhaseWorld automatically loads all valid worlds in the `templates`
   directory into memory.

### Commands

* `/phaseworld list [template|instance]`: List the loaded templates and the active instances (both without an argument).
* `/phaseworld create [template]`: Create a new instance from a template and teleport to it. Without a template, a
  player gets a form to pick one.
* `/phaseworld join [instance]`: Teleport to an instance (`template#id`). Without an instance, a form lists them.
* `/phaseworld close [instance] [confirm]`: Close an instance: the players in it are moved to the default world and its
  folder is deleted. Without an instance, a player closes the instance they are in. A player confirms it in a form
  (a warning sound when it opens, a dispose sound when the instance is closed); the console, or anyone who adds
  `confirm`, closes it at once after the console is told the command to confirm.
* `/phaseworld help`: List the sub commands you can use, with their usage and description.
* `/phaseworld reload`: Load the template worlds that were added to `plugin_data/PhaseWorld/templates/` after the
  server started (already loaded templates are kept).

The command needs the `phaseworld.command` permission (default: op). The client auto-completes the sub commands, the
template names and the instance names, using [libcommand](https://github.com/presentkim-pm/libcommand) `3.2`: it merges
its overloads into the command list, so it works along with other command completion plugins.

When a player joins an instance, the camera fades out and stays dark until the chunk the player arrives in is sent
(`PlayerPostChunkSendEvent`), then the fade is released and the success sound plays (at once without CameraAPI). The
template name and id are shown as a toast in the top right corner of the screen
([toast-utils](https://github.com/presentkim-pm/toast-utils) `1.0`; the action bar when the server does not require the
toast pack), and the "Moved to instance" chat message is left out. With `toast: false` the title and the chat message are used
as before. If the chunk is never sent, the fade is released after `join-fade-max-wait` seconds.
Creating an instance plays a confirm sound, and a failed command plays an error sound. The first time a player joins an
instance, an action bar hint tells how to switch and close instances (shown once per player, with
[play-sound-utils](https://github.com/presentkim-pm/play-sound-utils) `4.2`). The sounds follow `/feedbacksound` of each
player.

### Configuration

`plugin_data/PhaseWorld/config.yml`:

* `join-fade-max-wait` (default `3.0`): the longest time in seconds the camera fade of a join waits for the destination
  chunk. `0` releases the fade as soon as the fade-in is over.
* `toast` (default `true`): show the arrival in an instance as a toast instead of the title and the chat message. A toast
  needs the toast pack, which a server that requires its resource packs (`force_resources: true`) sends to everyone.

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

To create a new world instance:

```php
use pocketmine\Server;
use pocketmine\player\Player;

// Create an instance of 'arena_1'
// Returns the name of the created world (e.g., ".phase_instance/arena_1#a1b2c3d4")
$worldName = $plugin->createInstance("arena_1");

if ($worldName !== null) {
    $world = Server::getInstance()->getWorldManager()->getWorldByName($worldName);
    if ($world !== null) {
        // Teleport a player to the new instance
        /** @var Player $player */
        $player->teleport($world->getSafeSpawn());
    }
}
```

### Cleaning Up

Instances are removed automatically when their world is unloaded and when the plugin is disabled or the server stops;
stale instance folders left by a crash are deleted on the next start. To close an instance yourself:

```php
// Moves the players in it to the default world, unloads the world and deletes the instance folder
$plugin->closeInstance("arena_1#a1b2c3d4e5f6"); // false if there is no such instance or the unload was cancelled

// The world of an instance, or null
$world = $plugin->getInstanceWorld("arena_1#a1b2c3d4e5f6");
```

### Events

You can listen for `PhaseWorldInstanceCreateEvent` to handle logic immediately after an instance is created (e.g.,
initializing a minigame).

```php
use kim\present\phaseworld\event\PhaseWorldInstanceCreateEvent;
use pocketmine\event\Listener;

class MyListener implements Listener {
    public function onPhaseCreate(PhaseWorldInstanceCreateEvent $event) : void {
        $world = $event->getWorld();
        $templateName = $event->getTemplateName();
        
        // Initialize game logic for this world instance
    }
}
```

### Custom Instance Creation (Advanced)

If you want to create an instance manually without using `PhaseWorld::createInstance` (e.g., for custom naming or
management):

```php
use kim\present\phaseworld\PhaseWorld;
use pocketmine\Server;

$templateName = "arena_1";
// Generate a unique ID (format: template#uuid)
// Note: PhaseWorld relies on the "template#id" format to identify the template!
$instanceId = $templateName . "#" . bin2hex(random_bytes(6));
$relativePath = PhaseWorld::PHASE_INSTANCE_DIR . $instanceId;

// 1. Create the directory structure (required for PMMP to recognize it as a world)
$instancePath = Server::getInstance()->getDataPath() . "worlds/" . $relativePath;
@mkdir($instancePath, 0777, true);

// 2. Load the world
if(Server::getInstance()->getWorldManager()->loadWorld($relativePath)){
    $world = Server::getInstance()->getWorldManager()->getWorldByName($relativePath);
    // $world is now your volatile instance!
}
```

## 📂 Directory Structure

* `plugin_data/PhaseWorld/templates/`: Place your original world files here.
* `worlds/.phase_instance/`: This is where active instances live. **Do not modify this manually.**

## ⚠️ Limitations

* **Volatile Only**: Changes made in an instance are discarded when the world is unloaded.
* **Memory Usage**: Templates are cached in RAM. Large worlds will consume significant memory.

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

[project-icon]: https://raw.githubusercontent.com/presentkim-pm/PhaseWorld/main/assets/icon.png
