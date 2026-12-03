<?php

declare(strict_types=1);

namespace kim\present\phaseworld\tests;

use kim\present\phaseworld\config\PhaseWorldConfig;
use kim\present\phaseworld\event\PhaseWorldInstanceCreateEvent;
use kim\present\phaseworld\event\PhaseWorldInstancePreCreateEvent;
use kim\present\phaseworld\instance\InstanceCloseReason;
use kim\present\phaseworld\instance\InstanceCreateException;
use kim\present\phaseworld\instance\InstanceHost;
use kim\present\phaseworld\instance\InstanceManager;
use kim\present\phaseworld\task\AsyncDirectoryDeleteTask;
use kim\present\phaseworld\template\TemplateRegistry;
use kim\present\phaseworld\world\InstanceName;
use kim\present\phaseworld\world\PhaseWorldProvider;
use PHPUnit\Framework\TestCase;
use pocketmine\event\Event;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\event\RegisteredListener;
use pocketmine\event\world\WorldLoadEvent;
use pocketmine\plugin\Plugin;
use pocketmine\timings\TimingsHandler;
use pocketmine\world\format\io\data\BedrockWorldData;
use pocketmine\world\format\io\LoadedChunkData;
use pocketmine\world\format\io\WorldProvider;
use pocketmine\world\format\io\WorldProviderManager;
use pocketmine\world\format\io\WorldProviderManagerEntry;
use pocketmine\world\format\io\WritableWorldProvider;
use pocketmine\world\World;
use pocketmine\world\WorldCreationOptions;

/** The instance manager runs against a fake host, so no server is needed */
final class InstanceManagerTest extends TestCase{
    private string $worldsPath;
    private FakeInstanceHost $host;
    private int $changes = 0;

    /** @var list<array{RegisteredListener<*>, class-string<Event>}> */
    private array $listeners = [];

    protected function setUp() : void{
        $this->worldsPath = sys_get_temp_dir() . "/phaseworld-manager-" . bin2hex(random_bytes(6)) . "/";
        mkdir($this->worldsPath . ".phase_instance", 0777, true);
        $this->host = new FakeInstanceHost($this->worldsPath);
        $this->changes = 0;
    }

    protected function tearDown() : void{
        foreach($this->listeners as [$listener, $eventClass]){
            HandlerListManager::global()->getListFor($eventClass)->unregister($listener);
        }
        $this->listeners = [];
        AsyncDirectoryDeleteTask::deleteDirectory(rtrim($this->worldsPath, "/"));
    }

    /** @param list<string> $templates The names of the templates that are loaded */
    private function createManager(float $emptyTimeout = 0.0, array $templates = [], int $maxInstances = 0) : InstanceManager{
        $registry = $this->createRegistry($templates);
        $manager = new InstanceManager(
            $this->host,
            $registry,
            new PhaseWorldConfig(maxInstances: $maxInstances, emptyInstanceTimeout: $emptyTimeout)
        );
        $manager->setChangeListener(function() : void{ ++$this->changes; });
        $this->host->manager = $manager;
        return $manager;
    }

    /** @param list<string> $templates */
    private function createRegistry(array $templates) : TemplateRegistry{
        $entry = new class extends WorldProviderManagerEntry{
            public function __construct(){
                parent::__construct(static fn(string $path) : bool => is_file($path . "/level.dat"));
            }

            public function fromPath(string $path, \Logger $logger) : WorldProvider{
                return new class($path) implements WorldProvider{
                    public function __construct(private readonly string $path){}

                    public function getPath() : string{ return $this->path; }

                    public function getWorldMinY() : int{ return 0; }

                    public function getWorldMaxY() : int{ return 256; }

                    public function loadChunk(int $chunkX, int $chunkZ) : ?LoadedChunkData{ return null; }

                    public function doGarbageCollection() : void{}

                    public function getWorldData() : \pocketmine\world\format\io\WorldData{
                        return new BedrockWorldData($this->path . "/level.dat");
                    }

                    public function close() : void{}

                    public function getAllChunks(bool $skipCorrupted = false, ?\Logger $logger = null) : \Generator{
                        yield from [];
                    }

                    public function calculateChunkCount() : int{ return 0; }
                };
            }
        };
        $providers = new WorldProviderManager();
        $providers->addProvider($entry, "fake");
        $registry = new TemplateRegistry($this->host->getLogger(), $providers);
        foreach($templates as $name){
            $dir = $this->worldsPath . "templates/" . $name;
            mkdir($dir, 0777, true);
            BedrockWorldData::generate($dir, $name, new WorldCreationOptions());
            self::assertTrue($registry->load($name, $dir));
        }
        return $registry;
    }

    /**
     * @template TEvent of Event
     * @param class-string<TEvent>    $eventClass
     * @param \Closure(TEvent) : void $handler
     */
    private function listen(string $eventClass, \Closure $handler) : void{
        $listener = new RegisteredListener(
            $handler,
            EventPriority::NORMAL,
            self::createStub(Plugin::class),
            true,
            new TimingsHandler("phaseworld-test")
        );
        HandlerListManager::global()->getListFor($eventClass)->register($listener);
        $this->listeners[] = [$listener, $eventClass];
    }

    public static function makeWorld(string $folderName) : World{
        $class = new \ReflectionClass(World::class);
        $world = $class->newInstanceWithoutConstructor();
        $class->getProperty("folderName")->setValue($world, $folderName);
        return $world;
    }

    private function openInstance(InstanceManager $manager, string $name, string $template = "lobby") : World{
        $manager->register($name, $template);
        $world = self::makeWorld(".phase_instance/" . $name);
        $this->host->worlds[$world->getFolderName()] = $world;
        return $world;
    }

    public function testRegisterAddsOnceAndTellsTheListener() : void{
        $manager = $this->createManager();
        $manager->register("lobby#1", "lobby");
        $manager->register("lobby#1", "lobby");
        $manager->register(".phase_instance/lobby#2", "lobby");

        self::assertSame(2, $manager->count());
        self::assertSame(2, $this->changes);
        self::assertSame(["lobby#1", "lobby#2"], $manager->getNames());
        self::assertTrue($manager->isTemplateInUse("lobby"));
        self::assertFalse($manager->isTemplateInUse("arena"));
    }

    public function testRemoveForgetsAndTellsTheListener() : void{
        $manager = $this->createManager();
        $manager->register("lobby#1", "lobby");
        $this->changes = 0;

        $manager->remove("lobby#1");

        self::assertSame(0, $manager->count());
        self::assertFalse($manager->isTemplateInUse("lobby"));
        self::assertSame(1, $this->changes);
    }

    public function testRemoveOfAnUnknownInstanceOnlyDeletesTheFolder() : void{
        $manager = $this->createManager();
        $dir = $this->worldsPath . ".phase_instance/lobby#9";
        mkdir($dir);

        $manager->remove("lobby#9");

        self::assertSame(0, $this->changes);
        self::assertDirectoryDoesNotExist($dir);
    }

    public function testFolderWithFilesIsDeletedInTheBackgroundOnce() : void{
        $manager = $this->createManager();
        $dir = $this->worldsPath . ".phase_instance/lobby#1";
        mkdir($dir);
        file_put_contents($dir . "/level.dat", "x");

        $manager->remove("lobby#1");
        $manager->remove("lobby#1");

        self::assertCount(1, $this->host->deleteTasks);
        self::assertDirectoryExists($dir);

        $task = $this->host->deleteTasks[0];
        $task->onRun();
        $task->onCompletion();
        self::assertDirectoryDoesNotExist($dir);
    }

    public function testFolderIsDeletedAtOnceWhileTheServerShutsDown() : void{
        $manager = $this->createManager();
        $this->host->enabled = false;
        $dir = $this->worldsPath . ".phase_instance/lobby#1";
        mkdir($dir);
        file_put_contents($dir . "/level.dat", "x");

        $manager->remove("lobby#1");

        self::assertSame([], $this->host->deleteTasks);
        self::assertDirectoryDoesNotExist($dir);
    }

    public function testNoListenerCallWhileDisabled() : void{
        $manager = $this->createManager();
        $manager->register("lobby#1", "lobby");
        $this->changes = 0;
        $this->host->enabled = false;

        $manager->remove("lobby#1");

        self::assertSame(0, $this->changes);
    }

    public function testExternalUnloadRunsTheHooksWithTheExternalReason() : void{
        $manager = $this->createManager();
        $world = $this->openInstance($manager, "lobby#1");
        $calls = [];
        $manager->addPreCloseHook(function(World $world, string $name, InstanceCloseReason $reason) use (&$calls) : void{
            $calls[] = [$name, $reason];
        });

        $manager->handleUnload($world, false, true);

        self::assertSame([["lobby#1", InstanceCloseReason::EXTERNAL]], $calls);
    }

    public function testCancelledUnloadRunsNoHook() : void{
        $manager = $this->createManager();
        $world = $this->openInstance($manager, "lobby#1");
        $calls = 0;
        $manager->addPreCloseHook(function() use (&$calls) : void{ ++$calls; });

        $manager->handleUnload($world, true, true);

        self::assertSame(0, $calls);
    }

    public function testUnloadOfAnotherWorldRunsNoHook() : void{
        $manager = $this->createManager();
        $this->openInstance($manager, "lobby#1");
        $calls = 0;
        $manager->addPreCloseHook(function() use (&$calls) : void{ ++$calls; });

        $manager->handleUnload(self::makeWorld("world"), false, false);
        $manager->handleUnload(self::makeWorld(".phase_instance/lobby#7"), false, true);
        $manager->handleUnload(self::makeWorld(".phase_instance/lobby#1"), false, false);

        self::assertSame(0, $calls);
    }

    public function testThrowingHookDoesNotStopTheOthers() : void{
        $manager = $this->createManager();
        $world = $this->openInstance($manager, "lobby#1");
        $calls = 0;
        $manager->addPreCloseHook(static function() : void{ throw new \RuntimeException("broken"); });
        $manager->addPreCloseHook(function() use (&$calls) : void{ ++$calls; });

        $manager->handleUnload($world, false, true);

        self::assertSame(1, $calls);
        self::assertCount(1, $this->host->logged);
    }

    public function testDiscardClosesALoadedInstanceInsteadOfDeletingItsFolder() : void{
        $manager = $this->createManager();
        $name = "lobby#" . str_repeat("a", 12);
        $this->openInstance($manager, $name);
        $dir = $this->worldsPath . ".phase_instance/" . $name;
        mkdir($dir);

        self::assertTrue($manager->discard($name));

        self::assertSame([".phase_instance/" . $name], $this->host->unloaded);
        self::assertSame(1, $this->host->unloadCalls);
        self::assertSame(0, $manager->count());
    }

    public function testDiscardKeepsAnInstanceWhoseUnloadWasCancelled() : void{
        $manager = $this->createManager();
        $name = "lobby#" . str_repeat("a", 12);
        $this->openInstance($manager, $name);
        $this->host->cancelUnloads = true;

        self::assertFalse($manager->discard($name));
        self::assertSame(1, $manager->count());
    }

    public function testDiscardDeletesTheLeftoversOfAnInstanceWithoutAWorld() : void{
        $manager = $this->createManager();
        $name = "lobby#" . str_repeat("b", 12);
        $manager->register($name, "lobby");
        $dir = $this->worldsPath . ".phase_instance/" . $name;
        mkdir($dir);

        self::assertTrue($manager->discard(".phase_instance/" . $name));
        self::assertSame(0, $manager->count());
        self::assertDirectoryDoesNotExist($dir);
        self::assertFalse($manager->discard($name));
        self::assertSame(0, $this->host->unloadCalls);
    }

    public function testDiscardIgnoresNamesThatAreNotInstanceNames() : void{
        $manager = $this->createManager();
        $dir = $this->worldsPath . ".phase_instance/lobby#1";
        mkdir($dir);

        self::assertFalse($manager->discard("lobby#1"));
        self::assertFalse($manager->discard("../world"));
        self::assertDirectoryExists($dir);
    }

    public function testRemovedHookIsNotCalledAnymore() : void{
        $manager = $this->createManager();
        $this->openInstance($manager, "lobby#1");
        $calls = 0;
        $hook = function(World $world, string $name, InstanceCloseReason $reason) use (&$calls) : void{ ++$calls; };
        $manager->addPreCloseHook($hook);

        self::assertTrue($manager->removePreCloseHook($hook));
        self::assertFalse($manager->removePreCloseHook($hook));
        $manager->close("lobby#1");

        self::assertSame(0, $calls);
    }

    public function testCloseGivesTheReasonToTheHooks() : void{
        $manager = $this->createManager();
        $this->openInstance($manager, "lobby#1");
        $reasons = [];
        $manager->addPreCloseHook(function(World $world, string $name, InstanceCloseReason $reason) use (&$reasons) : void{
            $reasons[] = $reason;
        });

        self::assertTrue($manager->close("lobby#1", InstanceCloseReason::EMPTY_TIMEOUT));
        self::assertSame([InstanceCloseReason::EMPTY_TIMEOUT], $reasons);
        self::assertFalse($manager->close("lobby#404"));
    }

    public function testCancelledCloseReturnsFalseAndKeepsTheInstance() : void{
        $manager = $this->createManager();
        $this->openInstance($manager, "lobby#1");
        $this->host->cancelUnloads = true;
        $calls = 0;
        $manager->addPreCloseHook(function() use (&$calls) : void{ ++$calls; });

        self::assertFalse($manager->close("lobby#1"));
        self::assertSame(0, $calls);
        self::assertSame(1, $manager->count());
    }

    public function testCloseAllForcesTheUnloadEvenWhenCancelled() : void{
        $manager = $this->createManager();
        $this->openInstance($manager, "lobby#1");
        $this->host->worlds["world"] = self::makeWorld("world");
        $this->host->cancelUnloads = true;
        $reasons = [];
        $manager->addPreCloseHook(function(World $world, string $name, InstanceCloseReason $reason) use (&$reasons) : void{
            $reasons[] = $reason;
        });

        $manager->closeAll(InstanceCloseReason::PLUGIN_DISABLE);

        self::assertSame([InstanceCloseReason::PLUGIN_DISABLE], $reasons);
        self::assertSame([".phase_instance/lobby#1"], $this->host->unloaded);
        self::assertSame(0, $manager->count());

        // The forcing is over: a cancelled unload of anyone is skipped again
        $manager->register("lobby#2", "lobby");
        $manager->handleUnload(self::makeWorld(".phase_instance/lobby#2"), true, true);
        self::assertSame([InstanceCloseReason::PLUGIN_DISABLE], $reasons);
    }

    public function testEmptyInstanceIsClosedAfterTheTimeout() : void{
        $manager = $this->createManager(30.0);
        $manager->start();
        $this->openInstance($manager, "lobby#1");
        $manager->closeWhenEmpty("lobby#1");

        $this->host->tick = 599;
        $this->host->runRepeating();
        self::assertSame(1, $manager->count());

        $this->host->tick = 600;
        $this->host->runRepeating();
        self::assertSame(0, $manager->count());
        self::assertSame([".phase_instance/lobby#1"], $this->host->unloaded);
    }

    public function testInstanceThatAPlayerIsJoiningIsNotEmpty() : void{
        $manager = $this->createManager(30.0);
        $manager->start();
        $manager->setJoiningCheck(static fn(string $worldName) : bool => $worldName === ".phase_instance/lobby#1");
        $this->openInstance($manager, "lobby#1");
        $this->openInstance($manager, "lobby#2");
        $manager->closeWhenEmpty("lobby#1");
        $manager->closeWhenEmpty("lobby#2");

        $this->host->tick = 600;
        $this->host->runRepeating();

        self::assertSame([".phase_instance/lobby#2"], $this->host->unloaded);
        self::assertSame(["lobby#1"], $manager->getNames());

        // Once the join is over the count starts anew, from the first check without the join
        $manager->setJoiningCheck(null);
        $this->host->tick = 700;
        $this->host->runRepeating();
        self::assertSame(1, $manager->count());
        $this->host->tick = 1300;
        $this->host->runRepeating();
        self::assertSame(0, $manager->count());
    }

    public function testInstanceOfAnotherPluginIsNotClosedWhenEmpty() : void{
        $manager = $this->createManager(30.0);
        $manager->start();
        $this->openInstance($manager, "lobby#1");

        $this->host->tick = 6000;
        $this->host->runRepeating();

        self::assertSame(1, $manager->count());
        self::assertSame([], $this->host->unloaded);
    }

    public function testNoTimerWithoutTheTimeout() : void{
        $manager = $this->createManager();
        $manager->start();

        self::assertNull($this->host->repeating);
    }

    public function testCreateOfAnUnknownTemplateIsRefused() : void{
        $manager = $this->createManager(templates: ["lobby"]);

        self::assertSame(InstanceCreateException::TEMPLATE_NOT_FOUND, $this->createFailure($manager, "arena")->getReason());
        self::assertSame(0, $manager->count());
    }

    public function testCreateOverTheLimitIsRefused() : void{
        $manager = $this->createManager(templates: ["lobby"], maxInstances: 1);
        $manager->register("lobby#1", "lobby");

        self::assertSame(InstanceCreateException::LIMIT_REACHED, $this->createFailure($manager, "lobby")->getReason());
        self::assertSame(1, $manager->count());
        self::assertSame([], glob($this->worldsPath . ".phase_instance/*") ?: []);
    }

    public function testCancelledPreCreateEventMakesNoFolder() : void{
        $manager = $this->createManager(templates: ["lobby"]);
        $this->listen(PhaseWorldInstancePreCreateEvent::class, static function(PhaseWorldInstancePreCreateEvent $event) : void{
            $event->cancel();
        });

        self::assertSame(InstanceCreateException::CANCELLED, $this->createFailure($manager, "lobby")->getReason());
        self::assertSame([], glob($this->worldsPath . ".phase_instance/*") ?: []);
        self::assertSame(0, $this->host->loadCalls);
    }

    public function testCreateWhoseLoadFailsForgetsTheInstanceAndDeletesTheFolder() : void{
        $manager = $this->createManager(templates: ["lobby"]);
        $this->host->loadMode = "fail";

        $e = $this->createFailure($manager, "lobby");

        self::assertSame(InstanceCreateException::LOAD_FAILED, $e->getReason());
        self::assertSame(0, $manager->count());
        self::assertSame(0, $this->changes);
        self::assertSame([], glob($this->worldsPath . ".phase_instance/*") ?: []);
    }

    public function testCreateWhoseLoadThrowsKeepsTheCause() : void{
        $manager = $this->createManager(templates: ["lobby"]);
        $this->host->loadMode = "throw";

        $e = $this->createFailure($manager, "lobby");

        self::assertSame(InstanceCreateException::LOAD_FAILED, $e->getReason());
        self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
        self::assertSame(0, $manager->count());
        self::assertSame([], glob($this->worldsPath . ".phase_instance/*") ?: []);
    }

    public function testCreateWhoseWorldIsMissingAfterTheLoadFails() : void{
        $manager = $this->createManager(templates: ["lobby"]);
        $this->host->loadMode = "ghost";

        self::assertSame(InstanceCreateException::LOAD_FAILED, $this->createFailure($manager, "lobby")->getReason());
        self::assertSame(0, $manager->count());
        self::assertSame([], glob($this->worldsPath . ".phase_instance/*") ?: []);
    }

    public function testCreateRegistersTheInstanceAndTurnsTheAutosaveOff() : void{
        $manager = $this->createManager(templates: ["Lobby"]);
        $this->host->loadMode = "ok";
        $created = [];
        $this->listen(PhaseWorldInstanceCreateEvent::class, function(PhaseWorldInstanceCreateEvent $event) use (&$created) : void{
            $created[] = $event->getTemplateName();
        });

        $world = $manager->create("LOBBY");

        self::assertFalse($world->getAutoSave());
        self::assertSame(1, $manager->count());
        self::assertSame($world, $manager->getWorld(basename($world->getFolderName())));
        self::assertSame(["lobby"], array_values($manager->all()));
        self::assertSame(["lobby"], $created);
        self::assertSame(1, $this->changes);
    }

    public function testCreateOfANumericTemplateName() : void{
        $manager = $this->createManager(templates: ["123"]);
        $this->host->loadMode = "ok";

        $world = $manager->create("123");

        self::assertTrue($manager->isTemplateInUse("123"));
        self::assertSame("123", InstanceName::getTemplateName($world->getFolderName()));
    }

    public function testRegisterNormalizesTheTemplateName() : void{
        $manager = $this->createManager();
        $manager->register("Lobby#1", "Lobby");

        self::assertTrue($manager->isTemplateInUse("lobby"));
    }

    public function testWorldLoadEventRegistersAnInstanceOfThePhaseProvider() : void{
        $manager = $this->createManager();
        $manager->start();
        $handler = $this->host->listeners[WorldLoadEvent::class] ?? null;
        self::assertNotNull($handler);

        $instanceName = InstanceName::generate("lobby");
        $handler(new WorldLoadEvent(self::makePhaseWorld($instanceName)));
        $plain = self::makeWorld("world");
        (new \ReflectionProperty(World::class, "provider"))->setValue($plain, self::createStub(WritableWorldProvider::class));
        $handler(new WorldLoadEvent($plain));

        self::assertSame([$instanceName], $manager->getNames());
        self::assertSame(1, $this->changes);
    }

    public function testCleanupStaleDeletesOnlyTheFoldersOfThisPlugin() : void{
        $manager = $this->createManager();
        $base = $this->worldsPath . ".phase_instance/";
        $empty = InstanceName::generate("lobby");
        $full = InstanceName::generate("arena");
        $live = InstanceName::generate("lobby");
        mkdir($base . $empty);
        mkdir($base . $full);
        file_put_contents($base . $full . "/level.dat", "x");
        mkdir($base . $live);
        mkdir($base . "custom");
        mkdir($base . "custom#xyz");
        $manager->register($live, "lobby");

        $manager->cleanupStale();

        self::assertDirectoryDoesNotExist($base . $empty);
        self::assertDirectoryExists($base . $live);
        self::assertDirectoryExists($base . "custom");
        self::assertDirectoryExists($base . "custom#xyz");
        // The folder with files waits for the background task, which is one task for all of them
        self::assertDirectoryExists($base . $full);
        self::assertCount(1, $this->host->deleteTasks);
        $this->host->deleteTasks[0]->onRun();
        $this->host->deleteTasks[0]->onCompletion();
        self::assertDirectoryDoesNotExist($base . $full);
    }

    public function testCleanupStaleBatchesTheFoldersWithFilesInOneTask() : void{
        $manager = $this->createManager();
        $base = $this->worldsPath . ".phase_instance/";
        $names = [InstanceName::generate("lobby"), InstanceName::generate("lobby"), InstanceName::generate("arena")];
        foreach($names as $name){
            mkdir($base . $name);
            file_put_contents($base . $name . "/level.dat", "x");
        }

        $manager->cleanupStale();

        self::assertCount(1, $this->host->deleteTasks);
        $this->host->deleteTasks[0]->onRun();
        $this->host->deleteTasks[0]->onCompletion();
        foreach($names as $name){
            self::assertDirectoryDoesNotExist($base . $name);
        }
    }

    public function testEmptyInstanceWaitsAnotherTimeoutAfterACancelledClose() : void{
        $manager = $this->createManager(30.0);
        $manager->start();
        $this->openInstance($manager, "lobby#1");
        $manager->closeWhenEmpty("lobby#1");
        $this->host->cancelUnloads = true;

        $this->host->tick = 600;
        $this->host->runRepeating();
        self::assertSame(1, $this->host->unloadCalls);

        // The count restarted, so the next checks do not try again until the timeout is over
        $this->host->tick = 620;
        $this->host->runRepeating();
        $this->host->tick = 1199;
        $this->host->runRepeating();
        self::assertSame(1, $this->host->unloadCalls);

        $this->host->tick = 1200;
        $this->host->runRepeating();
        self::assertSame(2, $this->host->unloadCalls);
        self::assertSame(1, $manager->count());
    }

    public function testInstanceWithoutAWorldIsForgottenByTheTimer() : void{
        $manager = $this->createManager(30.0);
        $manager->start();
        $manager->register("lobby#1", "lobby");
        $this->changes = 0;

        $this->host->tick = 20;
        $this->host->runRepeating();

        self::assertSame(0, $manager->count());
        self::assertSame(1, $this->changes);
        self::assertCount(1, $this->host->logged);
        self::assertFalse($manager->isTemplateInUse("lobby"));
    }

    public function testCloseAllForgetsAnInstanceWhoseUnloadThrew() : void{
        $manager = $this->createManager();
        $this->openInstance($manager, "lobby#1");
        $this->openInstance($manager, "lobby#2");
        $this->host->throwOnUnload = true;

        $manager->closeAll(InstanceCloseReason::PLUGIN_DISABLE);

        self::assertSame(0, $manager->count());
        self::assertCount(2, $this->host->logged);
    }

    public function testAThrowingPreCreateHandlerCancelsTheCreation() : void{
        $manager = $this->createManager(templates: ["lobby"]);
        $this->host->loadMode = "ok";
        $this->listen(PhaseWorldInstancePreCreateEvent::class, static function() : void{ throw new \RuntimeException("boom"); });

        $e = $this->createFailure($manager, "lobby");

        self::assertSame(InstanceCreateException::CANCELLED, $e->getReason());
        self::assertSame(0, $manager->count());
        self::assertSame(["boom"], $this->host->logged);
    }

    public function testAThrowingCreateHandlerStillGivesTheInstance() : void{
        $manager = $this->createManager(templates: ["lobby"]);
        $this->host->loadMode = "ok";
        $this->listen(PhaseWorldInstanceCreateEvent::class, static function() : void{ throw new \RuntimeException("boom"); });

        $world = $manager->create("lobby");

        self::assertSame($world, $manager->getWorld(basename($world->getFolderName())));
        self::assertSame(["boom"], $this->host->logged);
    }

    public function testCreateFailsWhileThePluginIsDisabled() : void{
        $manager = $this->createManager(templates: ["lobby"]);
        $this->host->loadMode = "ok";
        $this->host->enabled = false;

        self::assertSame(InstanceCreateException::LOAD_FAILED, $this->createFailure($manager, "lobby")->getReason());
    }

    public function testTheSameHookIsAddedOnceAndRemovedOnce() : void{
        $manager = $this->createManager();
        $world = $this->openInstance($manager, "lobby#1");
        $calls = 0;
        $hook = function() use (&$calls) : void{ ++$calls; };

        self::assertTrue($manager->addPreCloseHook($hook));
        self::assertFalse($manager->addPreCloseHook($hook));
        $manager->handleUnload($world, false, true);
        self::assertSame(1, $calls);

        self::assertTrue($manager->removePreCloseHook($hook));
        self::assertFalse($manager->removePreCloseHook($hook));
        $manager->handleUnload($world, false, true);
        self::assertSame(1, $calls);
    }

    public function testAHookOfADisabledPluginIsSkippedAndDropped() : void{
        $manager = $this->createManager();
        $world = $this->openInstance($manager, "lobby#1");
        $owner = $this->createStub(Plugin::class);
        $owner->method("isEnabled")->willReturn(false);
        $calls = 0;
        $hook = function() use (&$calls) : void{ ++$calls; };
        $manager->addPreCloseHook($hook, $owner);

        $manager->handleUnload($world, false, true);

        self::assertSame(0, $calls);
        self::assertFalse($manager->removePreCloseHook($hook));
    }

    public function testAHookWithoutOwnerStillRunsWhileThePluginIsDisabled() : void{
        $manager = $this->createManager();
        $world = $this->openInstance($manager, "lobby#1");
        $calls = 0;
        $manager->addPreCloseHook(function() use (&$calls) : void{ ++$calls; });
        $this->host->enabled = false;

        $manager->handleUnload($world, false, true);

        self::assertSame(1, $calls);
    }

    public function testRemoveKeepsTheFolderOfAWorldThatIsStillLoaded() : void{
        $manager = $this->createManager();
        $this->openInstance($manager, "lobby#1");
        $dir = $this->worldsPath . ".phase_instance/lobby#1";
        mkdir($dir);

        $manager->remove("lobby#1");

        self::assertSame(0, $manager->count());
        self::assertDirectoryExists($dir);
    }

    private function createFailure(InstanceManager $manager, string $template) : InstanceCreateException{
        try{
            $manager->create($template);
        }catch(InstanceCreateException $e){
            return $e;
        }
        self::fail("The instance was created");
    }

    private static function makePhaseWorld(string $instanceName) : World{
        $world = self::makeWorld(".phase_instance/" . $instanceName);
        $providerClass = new \ReflectionClass(PhaseWorldProvider::class);
        $provider = $providerClass->newInstanceWithoutConstructor();
        $providerClass->getProperty("path")->setValue($provider, "/worlds/.phase_instance/" . $instanceName);
        (new \ReflectionProperty(World::class, "provider"))->setValue($world, $provider);
        return $world;
    }
}

/** @internal the host of the tests: nothing runs on a server */
final class FakeInstanceHost implements InstanceHost{
    public int $tick = 0;
    public bool $enabled = true;
    public bool $cancelUnloads = false;
    public bool $throwOnUnload = false;
    public int $unloadCalls = 0;
    public int $loadCalls = 0;

    /** What loadWorld() does: "fail" returns false, "throw" throws, "ghost" says true without a world, "ok" loads it */
    public string $loadMode = "fail";

    /** @var array<string, \Closure> */
    public array $listeners = [];
    public ?InstanceManager $manager = null;

    /** @var array<string, World> */
    public array $worlds = [];

    /** @var list<string> */
    public array $unloaded = [];

    /** @var list<AsyncDirectoryDeleteTask> */
    public array $deleteTasks = [];

    /** @var list<string> */
    public array $logged = [];

    public ?\Closure $repeating = null;

    private \Logger $logger;

    public function __construct(private readonly string $worldsPath){
        $logged = &$this->logged;
        $this->logger = new class($logged) implements \Logger{
            /** @param list<string> $logged */
            public function __construct(private array &$logged){}

            public function emergency($message){}

            public function alert($message){}

            public function critical($message){}

            public function error($message){}

            public function warning($message){ $this->logged[] = (string) $message; }

            public function notice($message){}

            public function info($message){}

            public function debug($message){}

            public function log($level, $message){}

            public function logException(\Throwable $e, $trace = null){ $this->logged[] = $e->getMessage(); }
        };
    }

    public function runRepeating() : void{
        if($this->repeating !== null){
            ($this->repeating)();
        }
    }

    public function getTick() : int{ return $this->tick; }

    public function isEnabled() : bool{ return $this->enabled; }

    public function getLogger() : \Logger{ return $this->logger; }

    public function getWorldsPath() : string{ return $this->worldsPath; }

    public function getWorldByName(string $worldName) : ?World{ return $this->worlds[$worldName] ?? null; }

    public function loadWorld(string $worldName) : bool{
        ++$this->loadCalls;
        switch($this->loadMode){
            case "throw":
                throw new \RuntimeException("cannot load");
            case "ghost":
                return true;
            case "ok":
                $this->worlds[$worldName] = InstanceManagerTest::makeWorld($worldName);
                return true;
            default:
                return false;
        }
    }

    /** Like WorldManager: the event is called first, and a cancelled one stops the unload unless it is forced */
    public function unloadWorld(World $world, bool $force) : bool{
        ++$this->unloadCalls;
        if($this->throwOnUnload){
            throw new \RuntimeException("cannot unload");
        }
        $this->manager?->handleUnload($world, $this->cancelUnloads, true);
        if($this->cancelUnloads && !$force){
            return false;
        }
        $this->unloaded[] = $world->getFolderName();
        unset($this->worlds[$world->getFolderName()]);
        // The provider is closed by the world, which removes the instance
        $this->manager?->remove($world->getFolderName());
        return true;
    }

    public function getLoadedWorlds() : array{ return array_values($this->worlds); }

    public function listen(string $eventClass, \Closure $handler) : void{ $this->listeners[$eventClass] = $handler; }

    public function scheduleRepeating(\Closure $task, int $intervalTicks) : void{ $this->repeating = $task; }

    public function submitDelete(AsyncDirectoryDeleteTask $task) : void{ $this->deleteTasks[] = $task; }
}
