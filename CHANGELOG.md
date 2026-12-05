# Changelog

## 3.0.2 (2026-12-05)

### 🐛 Fixes
- Players can join again when PhaseWorld is installed: the bundled libcommand is 3.2.1, whose command listener no longer
  reads the single target of a packet at `$targets[0]` (`DataPacketSendEvent` keeps the keys of the session list, so the
  join crashed on the `AvailableCommandsPacket`).

## 3.0.1 (2026-12-05)

### 🐛 Fixes
- The phar includes the toast resource pack of toast-utils again (fixed in the plugin builder), so the arrival is shown as
  a toast instead of falling back to the action bar.

## 3.0.0 (2026-12-05)

### ⚠️ Breaking changes
- The optional [CameraAPI](https://github.com/presentkim-pm/CameraAPI) plugin must be version `3.0` (`presentkim/cameraapi` `^3.0`);
  the join fade is sent as a `CameraFade` command.
- `empty-instance-timeout` only closes the instances made with `/phaseworld create`. The instances other plugins make
  with the API are never closed by the timer, they are left to those plugins.

### 🐛 Fixes
- The plugin enables on PocketMine-MP 5.51.3: `plugin.yml` no longer nests the sub command permissions under `children`
  (they are added to `phaseworld.command` when the command is made), and the `phaseworld.cmd` permission that the
  command sets first is registered.
- A phar built without the toast pack of toast-utils still enables, with a warning, and shows the arrival on the action
  bar.

## 2.8.0 (2026-12-03)

### 🔄 Changes
- The closing notice and the move out of a closing instance are only for the players who moved in with
  `/phaseworld create` or `/phaseworld join`. The players another plugin moved into an instance get nothing from
  PhaseWorld, so that plugin decides what they see (PocketMine moves them to the default world on unload).

### 🐛 Fixes
- Enabling the plugin again no longer adds its own pre-close hook a second time.

### 📝 Docs
- `closeInstance()` and `addInstancePreCloseHook()` describe who is moved and that a hook is added in `onEnable()`.

## 2.7.3 (2026-12-03)

### 🐛 Fixes
- The closing notice of the plugin is shown while the plugin is being disabled: its own pre-close hook has no owner.

### 📝 Docs
- Settings line of the start log lists `player-feedback-toggle` and `first-use-hint`.
- README and config.yml: reload after the copy, the limit of missing chunks, the hint delay, and the API constants and events.

## 2.7.2 (2026-12-03)

### 🐛 Fixes
- A handler of `PhaseWorldInstancePreCreateEvent` that throws is logged and cancels the creation (`CANCELLED`), and one of
  `PhaseWorldInstanceCreateEvent` that throws is logged without failing the creation.
- `createInstanceOrThrow()` throws `LOAD_FAILED` while the plugin is not enabled.
- The folder of an instance is never deleted while its world is still loaded.
- A player who could not be moved out of a closing instance is told that it is closing.
- A cancelled or replaced join lets go of its callback, and `isJoining()` no longer walks every pending join.
- Chunks missing from a template are remembered up to 65536 when `template-cache-max-chunks` is `0`.
- The finished wait of a player who left is dropped from the create limiter.
- Korean: particles of `create.joinFailed` and `join.failed` follow the instance name.

### ✨ New features
- `addInstancePreCloseHook()` takes the owner plugin: the hook is skipped and dropped once the owner is disabled. Adding
  the same closure again is ignored, and the method returns whether the hook was added.

### 🔄 Changes
- The world provider is given the template registry and the instance manager, so `registerInstance()` and
  `onInstanceWorldClosed()` (both `@internal`) are gone from `PhaseWorld`.

### 📝 Docs
- The README splits "Joining" from "Sounds and hints", lists `/feedbacksound`, puts the deprecated methods last, and
  describes the hook owner and the event handler exceptions.

### 🧪 Tests
- Tests for the event handler exceptions, the hook owner and duplicates, `create()` while disabled and `remove()` under a
  loaded world.

## 2.7.1 (2026-12-03)

### 🐛 Fixes
- Enabling the plugin again no longer fails with "Alias already assigned": the `phase` provider is registered first and
  only once.
- `removeInstance()` closes a loaded instance like `closeInstance()` does instead of deleting the folder under an open
  world, ignores names that are not instance names, and now returns whether something was removed.
- When another plugin cancels the teleport of a join, `create` or `leave`, the fade is released at once and the player is
  told. After `create` the instance stays open and the message says how to join it.
- `max-instances-per-player` above `max-instances` is warned about on start, the instance a player created is dropped
  from the limit when it closes, and the folder of a registered instance whose world is not loaded is deleted too.
- Chunks that do not exist no longer take the slots of `template-cache-max-chunks`.
- The create limits are checked before the template form opens. The `reload` message and the usage of `close` (now with
  `[confirm]`) are in line between English and Korean.

### ✨ New features
- `removeInstancePreCloseHook()` removes a hook added with `addInstancePreCloseHook()`.

### 🔄 Changes
- `getTemplates()` is documented as `array<int|string, TemplateData>`, and the property used to copy the world data is
  looked up once.

### 📝 Docs
- The README names `5.44` for the legacy branch, lists `cloneChunkData()` and the new methods, explains `first-use-hint`
  and the copy cost on the main thread, and has the hook text in order.

### 🧪 Tests
- Tests for `removeInstance()`, the hook removal, the notice of a closing instance, the create limit check, missing
  chunks and the provider registration.

## 2.7.0 (2026-12-03)

### ✨ New features
- `max-instances-per-player` and `create-cooldown` limit what one player can make with `/phaseworld create`. Both are
  off by default and only the command is bound by them.
- `/phaseworld reload force` opens every template without open instances again, and `PhaseWorld::reloadTemplates()` takes
  a `$force` argument.
- A key that is not known in `config.yml` is warned about with the closest known key, and the settings in effect are
  logged in one line on start.

### 🔄 Changes
- `reload` sees a change in the files of `db/` or `region/` too, not only in `level.dat`.
- The usage and hint messages take the command name, the list tells how to join only to a player who may join, the join
  form leaves out the instance the player is in, and an instance without an id is shown by its whole name.
- The stale instance folders with files are deleted in one background task.

### 🐛 Fixes
- A template folder named with digits only (e.g. `123`) no longer breaks `reload` with a `TypeError`.
- `closeAll()` forgets an instance whose unload threw, and the empty instance timer forgets a registered instance whose
  world is not loaded.
- The delayed release of a join does not keep a player who left in memory.

### 📝 Docs
- The README lists the missing methods, the limits of `reload`, the memory estimate with instances, and what happens to
  the players when an instance is closed. The docs of the close hook and event name the forced unload.

### 🧪 Tests
- Tests for `create()`, the world load registration, the stale cleanup, the timer after a cancelled close, a failing
  unload, numeric template names, the change signature and the player limits.

## 2.6.1 (2026-12-03)

### 🔄 Changes
- `empty-instance-timeout` has a lower limit: a value above `0` is raised to `join-fade-max-wait` + 5 seconds (at least
  10) with a warning, and an instance that a player is moving into is not counted as empty.
- `reload` opens only the templates whose `level.dat` (or folder) changed since they were opened, and only those are
  reported as kept when they have open instances.
- `/phaseworld list` tells how to move to an instance, and the create message is left out when a player moves in.
- `PhaseWorld::getTemplates()` is deprecated in favor of `getTemplateNames()` and `getTemplate()`.

### 🐛 Fixes
- An instance is registered when its world loads and not when the provider is made, so a `WorldManager::loadWorld()`
  that fails after the provider was made no longer leaves an instance behind that takes a slot of `max-instances`.
- A failed `create` removes the instance from the completion list as well.
- The phase provider only matches folders directly in `.phase_instance`.
- The return point of a player is kept until the move out of an instance starts, and the "you were moved" notice is
  not sent when there is no world to move to.
- Listing every chunk of a template copies only the cached chunks, and a pending join holds the world name instead of
  the world.
- No empty-instance timer entries are kept when `empty-instance-timeout` is off.

### 📝 Docs
- The README documents the per-template chunk cache limit with a memory estimate, the limits of `join-fade-max-wait`,
  the folders `reload` and the stale cleanup leave alone, and that a hook does not run for a forced unload that a plugin
  cancelled.

### 🧪 Tests
- The instance manager is tested through a small `InstanceHost` interface: registering, removing, the unload hooks,
  closing all instances, the empty timer and the deleting of folders.

## 2.6.0 (2026-12-03)

### ✨ New features
- API: `getTemplateNames()`, `PhaseWorldInstancePreCreateEvent::getInstanceName()` (the name is chosen before the event),
  `PhaseWorldInstanceCloseEvent::getReason()` and the new `InstanceCloseReason::EXTERNAL` for an unload by another plugin,
  and `TemplateData::cloneChunk()`.
- The instance form shows how many players are in each instance.

### 🔄 Changes
- The pre-close hooks run when an instance is about to be unloaded and only if no plugin cancelled the `WorldUnloadEvent`,
  whoever unloads it (`closeInstance()`, `empty-instance-timeout`, the disabling of the plugin or another plugin). Before,
  they ran first, so players were moved and told even when a plugin cancelled the close.
- The first-use hint only mentions the sub commands the player may use, and the chat message of a join with `toast: false`
  is sent when the player arrives, together with the title.
- `PhaseWorld::cloneChunkData()` is deprecated in favor of `TemplateData::cloneChunk()`, and `TemplateData::close()` is
  marked `@internal`: the registry closes the templates.

### 🐛 Fixes
- An instance that another plugin loaded with `WorldManager::loadWorld()` is registered by the provider now, so
  `closeInstance()` finds it and `reload` no longer closes a template that it uses (which made loading chunks throw).
- The timer of `empty-instance-timeout` left an entry for every instance it closed.
- `reload` closes a template before it opens its folder again, because LevelDB locks its folder. A folder that fails to
  open then removes the template and is reported as skipped. Folders that start with a dot are ignored, a folder that is
  not a world is a warning, and an unreadable `templates` folder stops the reload with a message.
- `/phaseworld leave` tells when there is no world to move to, and a player who closes an instance is not told about it
  again.
- An empty instance folder is deleted without an async task, and the delete task calls back also when it crashes.
- `getAllChunks()` passes `skipCorrupted` on to the provider.
- The Korean message of `reload` for templates that are in use is reworded.

## 2.5.0 (2026-12-03)

### ✨ New features
- `/phaseworld leave` takes a player out of an instance without closing it, back to where they were before they moved
  into an instance (the spawn of the default world if that world is gone).
- When an instance is closed (by the command, another plugin or `empty-instance-timeout`), the players in it are told and
  moved out first. When the plugin is disabled they are only told. The console command to confirm a close shows how many
  players are in the instance.
- `/phaseworld reload` also opens the templates without open instances again to pick up changes, removes the templates
  whose folder is gone, warns about folders whose names differ only by case, and reports every group with the names
  (loaded, reloaded, removed, kept because of open instances, skipped).
- The messages of a failed `create` tell why: no such template, `max-instances` reached, cancelled by a plugin, folder
  failed or world failed to load.
- A player who opens the create or join form with nothing to pick gets a message (with where the `templates` folder is)
  instead of an empty form, and joining the instance the player is in already says so instead of fading again.
- A permission for each sub command: `phaseworld.command.list`, `.create`, `.join`, `.leave`, `.close`, `.reload` and
  `.help`, all op by default and all children of `phaseworld.command`.
- New `config.yml` options: `feedback-sound`, `player-feedback-toggle` (default `false`, so `/feedbacksound` is only
  registered when turned on), `first-use-hint`, `max-instances`, `empty-instance-timeout` and `template-cache-max-chunks`.
  A value of the wrong type is replaced by the default, and a value out of range is set to the nearest limit; both are
  logged as a warning.
- API: `createInstanceOrThrow()` with `InstanceCreateException` (the reason is one of `TEMPLATE_NOT_FOUND`, `LIMIT_REACHED`,
  `CANCELLED`, `DIRECTORY_FAILED` and `LOAD_FAILED`), `reloadTemplates()`, `getInstanceName(World)`,
  `addInstancePreCloseHook()`, the cancellable `PhaseWorldInstancePreCreateEvent`, `PhaseWorldInstanceCloseEvent` and
  `PhaseWorldInstanceCreateEvent::getInstanceName()`.

### 🔄 Changes
- Requires config-reader `^1.4`.
- The first-use hint is shorter and points to `/phaseworld leave` and `/phaseworld help`, instead of telling players to close
  an instance they may share.
- `closeInstance()` takes an optional reason, and `PhaseWorld` hands the templates and the instances to `TemplateRegistry`
  and `InstanceManager`. The public methods are the same.
- The chunk cache of a template keeps the chunks that the provider made as they are instead of cloning them twice.
- PHPStan level 9 with the strict rules runs in CI (`composer analyse`).
- The Korean messages are tidied, the `phaseworld.command.onlyPlayer` key is removed in favor of `commands.generic.onlyPlayer`,
  and `commands.generic.permission` is red like the other errors.
- A template folder with `#` in its name is refused, with the reason in the log, and an instance name is split at its last `#`.
- At startup only folders named `template#id` in `.phase_instance` are deleted, and ones of live instances are skipped.

### 🐛 Fixes
- Closing an instance, the autosave and the server stop no longer overwrite the `level.dat` of the template (the name and
  the time of the instance were written into it). Instances are never saved to disk now.
- Template names are not case-sensitive in the API: `createInstance("Lobby")` found no template before, and left an empty
  folder. The template is checked before the folder is made.
- A template folder with `#` in its name could be listed but never made an instance.
- A folder that could not be deleted is reported in the log instead of being ignored, and an instance folder is never
  deleted twice at once.
- `onDisable` catches every `\Throwable`, and a `templates` folder that cannot be made disables the plugin with a clear
  message.

## 2.4.0 (2026-12-02)

### ✨ New features
- The arrival in an instance is shown as a toast in the top right corner of the screen with
  [toast-utils](https://github.com/presentkim-pm/toast-utils) 1.0 (the template name, the instance id and an ender pearl icon),
  instead of the title and the chat message. A server that does not require the toast pack shows it on the action bar,
  and the first-use hint waits until it is gone.
- `toast` in `config.yml` (default `true`): `false` shows the title and the chat message as before.

### 🔄 Changes
- Requires toast-utils `^1.0`.

## 2.3.0 (2026-12-02)

### ✨ New features
- The camera fade of a join is released when the chunk the player arrives in is sent (`PlayerPostChunkSendEvent`), instead
  of after a fixed 14 ticks. The fade-in is always waited for, and `join-fade-max-wait` (new `config.yml`, default `3.0`
  seconds) is the longest wait if the chunk is never sent. The title and the success sound come when the fade is released.
- `/phaseworld close` asks a player to confirm with a dangerous confirm form
  ([closure-form-utils](https://github.com/presentkim-pm/closure-form-utils) 2.1: a warning sound when it opens, a dispose
  sound when the instance is closed). The console gets the command to confirm, and `close <instance> confirm` closes without
  the form.
- `/phaseworld help` lists the sub commands with their usage and description, the template, instance and type parameters
  have display names, and the Korean messages for the syntax error and the help are included
  ([libcommand](https://github.com/presentkim-pm/libcommand) 3.2).
- `/feedbacksound [on|off|volume <0~1>]` lets each player turn the feedback sounds off or lower them
  ([play-sound-utils](https://github.com/presentkim-pm/play-sound-utils) 4.2).
- The first time a player joins an instance, an action bar hint tells how to switch and close instances (shown once per
  player, in every plugin that uses play-sound-utils).

### 🔄 Changes
- Requires libcommand `^3.2`, play-sound-utils `^4.2` and closure-form-utils `^2.1`.

## 2.2.0 (2026-12-01)

### ✨ New features
- `/phaseworld` is built on [libcommand](https://github.com/presentkim-pm/libcommand) 3.1: the sub commands are overloads with
  typed parameters, and the template and instance names are dynamic enums (`phaseworld.template`, `phaseworld.instance`)
  that are updated when templates are loaded and instances are created or closed. The overloads are merged into the packet,
  so the command lives with other command completion plugins.
- Joining an instance shows its template name as the title and its id as the subtitle, with a success sound, when the camera
  fade is over (at once without CameraAPI). Creating an instance plays a confirm sound, and every failure plays an error
  sound. Only players get the title and the sounds ([play-sound-utils](https://github.com/presentkim-pm/play-sound-utils) 4.1).
- The messages of libcommand (usage, invalid argument, ...) are translated into Korean.

### 🔄 Changes
- A wrong sub command or argument shows the usage of libcommand (`Usage: /phaseworld <list | create | ...>`) instead of the
  plugin's own usage message. The permission (`phaseworld.command`), the aliases and what the sub commands do are the same.
- The locale key `phaseworld.command.description` is now `commands.phaseworld.description`, and the unused
  `phaseworld.command.usage` and `phaseworld.command.join.usage` are removed.
- The plugin no longer rewrites `AvailableCommandsPacket` itself (`PhaseWorldCommandCompleter` is removed).

## 2.1.0 (2026-12-01)

### ✨ New features
- `/phaseworld join [instance]` teleports to an instance (a form lists them without an argument).
- `/phaseworld close [instance]` closes an instance, or the instance the player is in without an argument.
- The client auto-completes the sub commands, the template names and the instance names again. The template and
  instance names are updated while playing.
- Messages, forms and the command description follow each player's language, with English and Korean included
  ([libmultilingual](https://github.com/presentkim-pm/libmultilingual) 2.1, bundled into the phar).
- API: `PhaseWorld::closeInstance()`, `PhaseWorld::getInstanceWorld()` and `PhaseWorld::getInstanceNames()`.
  `PhaseWorld::loadTemplatesFromDirectory()` returns the number of newly loaded templates.

### 🔄 Changes
- `/phaseworld list` without an argument lists both the templates and the instances, and `/phaseworld list instance`
  prints the list for players too (the teleport form moved to `/phaseworld join`).
- A wrong sub command shows the usage in the sender's language instead of PocketMine-MP's generic usage message.

### 🐛 Fixes
- Instance folders were left in `worlds/.phase_instance/` until the next start when the plugin was disabled or the
  server stopped, because their delete task was submitted while the async pool was shutting down. The instance worlds
  are now unloaded before the templates are closed and their folders are deleted right away.

## 2.0.0 (2026-11-27)

The plugin version for the original [pmmp/PocketMine-MP](https://github.com/pmmp/PocketMine-MP) 5.x is kept on the
[`legacy/pmmp-5.44`](https://github.com/presentkim-pm/PhaseWorld/tree/legacy/pmmp-5.44) branch.

### ⚠️ Breaking changes
- Targets [axolotl-pm/PocketMine-MP](https://github.com/axolotl-pm/PocketMine-MP) `5.51` (BedrockProtocol 64,
  Bedrock `1.26.60`) and **PHP 8.4+**.
- Distributed as a phar from GitHub Releases. `libasynform` 2.0 and `await-generator` are installed
  with Composer and bundled into the phar.
- The optional dependency on the RoMo `CommandCore` virion is removed (it is not published as a Composer package):
  `/phaseworld` is a plain PocketMine-MP command, so the client no longer auto-completes its sub commands and the
  template names. `TemplateDataEnum` was removed together with it.
- Sources moved from `src/kim/present/phaseworld/` to `src/` (`src-namespace-prefix` in `plugin.yml`); class names are unchanged.
- `PhaseWorld::removeInstance()` takes the instance name (`template#id`) and also accepts a full world name; it only
  forgets the instance and deletes its folder, the world has to be unloaded through the `WorldManager`.

### 🔄 Changes
- Optional CameraAPI `2.0` teleport fade (`softdepend: CameraAPI`).
- Instance ids come from `random_bytes()` instead of `mt_rand()`.
- `composer.json` and PHPUnit tests (world data cloning, template chunk cache, async directory delete, class loading) added.

### 🐛 Fixes
- Every instance of a template shared the template's world data NBT, because the world data was only shallow-cloned:
  renaming, the time, the weather and the spawn of one instance changed all the other instances and the template.
  Each instance now gets its own copy.
- Unloaded instances were never removed from `PhaseWorld::getInstances()`: the instance list is keyed by
  `.phase_instance/template#id`, but the provider reported the bare `template#id`.
- `/phaseworld list instance` on the console printed the template names instead of the instance names.
- `/phaseworld reload` logged a warning ("Failed to load template") for every template that was already loaded.
- A form closed because the player disconnected (`FormValidationException` from libasynform 2.0) is no longer an
  unhandled error in the template / instance list forms.
