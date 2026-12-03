<?php

declare(strict_types=1);

namespace kim\present\phaseworld\tests;

use kim\present\phaseworld\config\PhaseWorldConfig;
use kim\present\phaseworld\instance\InstanceCloseReason;
use kim\present\phaseworld\instance\InstanceHost;
use kim\present\phaseworld\instance\InstanceManager;
use kim\present\phaseworld\task\AsyncDirectoryDeleteTask;
use kim\present\phaseworld\template\TemplateRegistry;
use PHPUnit\Framework\TestCase;
use pocketmine\event\Event;
use pocketmine\world\format\io\WorldProviderManager;
use pocketmine\world\World;

/** The instance manager runs against a fake host, so no server is needed */
final class InstanceManagerTest extends TestCase{
    private string $worldsPath;
    private FakeInstanceHost $host;
    private int $changes = 0;

    protected function setUp() : void{
        $this->worldsPath = sys_get_temp_dir() . "/phaseworld-manager-" . bin2hex(random_bytes(6)) . "/";
        mkdir($this->worldsPath . ".phase_instance", 0777, true);
        $this->host = new FakeInstanceHost($this->worldsPath);
        $this->changes = 0;
    }

    protected function tearDown() : void{
        AsyncDirectoryDeleteTask::deleteDirectory(rtrim($this->worldsPath, "/"));
    }

    private function createManager(float $emptyTimeout = 0.0) : InstanceManager{
        $registry = new TemplateRegistry($this->host->getLogger(), new WorldProviderManager());
        $manager = new InstanceManager($this->host, $registry, new PhaseWorldConfig(emptyInstanceTimeout: $emptyTimeout));
        $manager->setChangeListener(function() : void{ ++$this->changes; });
        $this->host->manager = $manager;
        return $manager;
    }

    private static function makeWorld(string $folderName) : World{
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

    public function testNoTimerWithoutTheTimeout() : void{
        $manager = $this->createManager();
        $manager->start();

        self::assertNull($this->host->repeating);
    }
}

/** @internal the host of the tests: nothing runs on a server */
final class FakeInstanceHost implements InstanceHost{
    public int $tick = 0;
    public bool $enabled = true;
    public bool $cancelUnloads = false;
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

    public function loadWorld(string $worldName) : bool{ return false; }

    /** Like WorldManager: the event is called first, and a cancelled one stops the unload unless it is forced */
    public function unloadWorld(World $world, bool $force) : bool{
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

    public function listen(string $eventClass, \Closure $handler) : void{}

    public function scheduleRepeating(\Closure $task, int $intervalTicks) : void{ $this->repeating = $task; }

    public function submitDelete(AsyncDirectoryDeleteTask $task) : void{ $this->deleteTasks[] = $task; }
}
