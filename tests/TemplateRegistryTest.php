<?php

declare(strict_types=1);

namespace kim\present\phaseworld\tests;

use kim\present\phaseworld\task\AsyncDirectoryDeleteTask;
use kim\present\phaseworld\template\ReloadResult;
use kim\present\phaseworld\template\TemplateRegistry;
use PHPUnit\Framework\TestCase;
use pocketmine\world\format\io\data\BedrockWorldData;
use pocketmine\world\format\io\LoadedChunkData;
use pocketmine\world\format\io\WorldProvider;
use pocketmine\world\format\io\WorldProviderManager;
use pocketmine\world\format\io\WorldProviderManagerEntry;
use pocketmine\world\WorldCreationOptions;

final class TemplateRegistryTest extends TestCase{

    private string $dir;
    private int $opened = 0;
    private int $closed = 0;
    private int $changes = 0;

    /** @var list<string> "open" and "close" in the order the providers did it */
    private array $events = [];

    /** @var list<string> */
    private array $warnings = [];

    protected function setUp() : void{
        $this->dir = sys_get_temp_dir() . "/phaseworld-registry-" . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->opened = $this->closed = $this->changes = 0;
        $this->events = [];
        $this->warnings = [];
    }

    protected function tearDown() : void{
        AsyncDirectoryDeleteTask::deleteDirectory($this->dir);
    }

    private function makeWorld(string $folder) : void{
        mkdir($this->dir . "/" . $folder);
        BedrockWorldData::generate($this->dir . "/" . $folder, $folder, new WorldCreationOptions());
    }

    /** Makes the folder look edited since it was opened */
    private function touchLevel(string $folder) : void{
        touch($this->dir . "/" . $folder . "/level.dat", time() + 100);
    }

    public function testReloadLeavesUnchangedTemplatesOpen() : void{
        $this->makeWorld("lobby");
        $registry = $this->createRegistry();
        $registry->loadNew($this->dir);
        $lobby = $registry->get("lobby");

        $unchanged = $registry->reload($this->dir, static fn(string $name) : bool => false);

        self::assertSame([], $unchanged->refreshed);
        self::assertSame([], $unchanged->keptInUse);
        self::assertFalse($unchanged->hasChanges());
        self::assertSame($lobby, $registry->get("lobby"));
        self::assertFalse($lobby?->isClosed());

        // A change is picked up once, then the new mtime is the one that counts
        $this->touchLevel("lobby");
        self::assertSame(["lobby"], $registry->reload($this->dir, static fn(string $name) : bool => false)->refreshed);
        self::assertSame([], $registry->reload($this->dir, static fn(string $name) : bool => false)->refreshed);
    }

    private function createRegistry() : TemplateRegistry{
        $test = $this;
        $entry = new class($test) extends WorldProviderManagerEntry{
            public function __construct(private readonly TemplateRegistryTest $test){
                parent::__construct(static fn(string $path) : bool => is_file($path . "/level.dat"));
            }

            public function fromPath(string $path, \Logger $logger) : WorldProvider{
                $this->test->onOpened();
                $test = $this->test;
                return new class($path, $test) implements WorldProvider{
                    public function __construct(private readonly string $path, private readonly TemplateRegistryTest $test){}

                    public function getPath() : string{ return $this->path; }

                    public function getWorldMinY() : int{ return 0; }

                    public function getWorldMaxY() : int{ return 256; }

                    public function loadChunk(int $chunkX, int $chunkZ) : ?LoadedChunkData{ return null; }

                    public function doGarbageCollection() : void{}

                    public function getWorldData() : \pocketmine\world\format\io\WorldData{
                        return new BedrockWorldData($this->path . "/level.dat");
                    }

                    public function close() : void{ $this->test->onClosed(); }

                    public function getAllChunks(bool $skipCorrupted = false, ?\Logger $logger = null) : \Generator{
                        yield from [];
                    }

                    public function calculateChunkCount() : int{ return 0; }
                };
            }
        };
        $providers = new WorldProviderManager();
        $providers->addProvider($entry, "fake");

        $warnings = &$this->warnings;
        $logger = new class($warnings) implements \Logger{
            /** @param list<string> $warnings */
            public function __construct(private array &$warnings){}

            public function emergency($message){}

            public function alert($message){}

            public function critical($message){}

            public function error($message){}

            public function warning($message){ $this->warnings[] = (string) $message; }

            public function notice($message){}

            public function info($message){}

            public function debug($message){}

            public function log($level, $message){}

            public function logException(\Throwable $e, $trace = null){}
        };
        return new TemplateRegistry($logger, $providers, 0, function() : void{ ++$this->changes; });
    }

    public function onOpened() : void{
        ++$this->opened;
        $this->events[] = "open";
    }

    public function onClosed() : void{
        ++$this->closed;
        $this->events[] = "close";
    }

    public function testLoadNewLoadsFoldersOnce() : void{
        $this->makeWorld("Lobby");
        $this->makeWorld("arena");
        $registry = $this->createRegistry();

        self::assertSame(2, $registry->loadNew($this->dir));
        self::assertSame(0, $registry->loadNew($this->dir));
        self::assertEqualsCanonicalizing(["arena", "lobby"], array_keys($registry->all()));
        self::assertNotNull($registry->get("LOBBY"));
        self::assertSame(2, $this->changes);
    }

    public function testFolderNameWithSeparatorIsRefused() : void{
        $this->makeWorld("sky#2");
        $registry = $this->createRegistry();

        self::assertSame(0, $registry->loadNew($this->dir));
        self::assertSame([], $registry->all());
        self::assertCount(1, $this->warnings);
        self::assertStringContainsString("#", $this->warnings[0]);
    }

    public function testReloadLoadsRefreshesAndRemoves() : void{
        $this->makeWorld("lobby");
        $this->makeWorld("old");
        $registry = $this->createRegistry();
        $registry->loadNew($this->dir);
        $oldLobby = $registry->get("lobby");
        self::assertNotNull($oldLobby);
        $this->touchLevel("lobby");

        $this->makeWorld("new");
        AsyncDirectoryDeleteTask::deleteDirectory($this->dir . "/old");
        $result = $registry->reload($this->dir, static fn(string $name) : bool => false);

        self::assertSame(["new"], $result->loaded);
        self::assertSame(["lobby"], $result->refreshed);
        self::assertSame(["old"], $result->removed);
        self::assertSame([], $result->keptInUse);
        self::assertSame([], $result->skipped);
        self::assertTrue($result->hasChanges());
        self::assertSame(["lobby", "new"], array_keys($registry->all()));
        self::assertTrue($oldLobby->isClosed());
        self::assertNotSame($oldLobby, $registry->get("lobby"));
    }

    public function testReloadKeepsTemplatesInUse() : void{
        $this->makeWorld("lobby");
        $this->makeWorld("old");
        $registry = $this->createRegistry();
        $registry->loadNew($this->dir);
        $lobby = $registry->get("lobby");
        $old = $registry->get("old");
        AsyncDirectoryDeleteTask::deleteDirectory($this->dir . "/old");
        $this->touchLevel("lobby");

        $result = $registry->reload($this->dir, static fn(string $name) : bool => true);

        self::assertEqualsCanonicalizing(["lobby", "old"], $result->keptInUse);
        self::assertSame([], $result->refreshed);
        self::assertSame([], $result->removed);
        self::assertFalse($result->hasChanges());
        self::assertSame($lobby, $registry->get("lobby"));
        self::assertSame($old, $registry->get("old"));
        self::assertFalse($old?->isClosed());
    }

    public function testReloadWarnsAboutFoldersThatDifferOnlyInCase() : void{
        $this->makeWorld("Lobby");
        $this->makeWorld("lobby");
        $registry = $this->createRegistry();

        $result = $registry->reload($this->dir, static fn(string $name) : bool => false);

        self::assertSame(["lobby"], $result->loaded);
        self::assertSame(["lobby"], $result->skipped); // "Lobby" sorts first, so "lobby" is the ignored duplicate
        self::assertCount(1, $this->warnings);
        self::assertSame(1, $this->opened);
    }

    public function testCloseAllClosesEveryTemplate() : void{
        $this->makeWorld("a");
        $this->makeWorld("b");
        $registry = $this->createRegistry();
        $registry->loadNew($this->dir);

        $registry->closeAll();

        self::assertSame(2, $this->closed);
        self::assertSame([], $registry->all());
    }

    public function testReloadClosesTheOldTemplateBeforeOpeningTheFolderAgain() : void{
        $this->makeWorld("lobby");
        $registry = $this->createRegistry();
        $registry->loadNew($this->dir);
        $this->events = [];
        $this->touchLevel("lobby");

        $registry->reload($this->dir, static fn(string $name) : bool => false);

        // A LevelDB folder is locked while it is open, so it has to be closed before it is opened again
        self::assertSame(["close", "open"], $this->events);
    }

    public function testReloadReportsAFolderThatCannotBeRead() : void{
        $this->makeWorld("lobby");
        $registry = $this->createRegistry();
        $registry->loadNew($this->dir);

        $result = $registry->reload($this->dir . "/missing", static fn(string $name) : bool => false);

        self::assertTrue($result->unreadable);
        self::assertFalse($result->hasChanges());
        self::assertNotNull($registry->get("lobby"));
    }

    public function testHiddenFoldersAreSkipped() : void{
        $this->makeWorld(".git");
        $this->makeWorld("lobby");
        $registry = $this->createRegistry();

        self::assertSame(1, $registry->loadNew($this->dir));
        self::assertSame(["lobby"], array_keys($registry->all()));
    }

    public function testNumericFolderNamesWorkInEveryStepOfAReload() : void{
        $this->makeWorld("123");
        $this->makeWorld("456");
        $registry = $this->createRegistry();
        $inUse = [];
        $isInUse = static function(string $name) use (&$inUse) : bool{
            return in_array($name, $inUse, true);
        };

        $first = $registry->reload($this->dir, $isInUse);
        self::assertSame(["123", "456"], $first->loaded);
        self::assertNotNull($registry->get("123"));

        $this->touchLevel("123");
        $this->touchLevel("456");
        $inUse = ["456"];
        $second = $registry->reload($this->dir, $isInUse);
        self::assertSame(["123"], $second->refreshed);
        self::assertSame(["456"], $second->keptInUse);

        $inUse = [];
        AsyncDirectoryDeleteTask::deleteDirectory($this->dir . "/123");
        $third = $registry->reload($this->dir, $isInUse);
        self::assertSame(["123"], $third->removed);
        self::assertNull($registry->get("123"));
        self::assertSame(["456"], array_map(strval(...), array_keys($registry->all())));
    }

    public function testLoadNewAndLoadAcceptANumericName() : void{
        $this->makeWorld("42");
        $registry = $this->createRegistry();

        self::assertSame(1, $registry->loadNew($this->dir));
        self::assertNotNull($registry->get("42"));
        self::assertFalse($registry->load("42", $this->dir . "/42"));
    }

    public function testReloadResultHoldsStringsEvenForIntegerKeys() : void{
        $result = new ReloadResult([123], [4 => 5], [], ["6"], [7]);

        self::assertSame(["123"], $result->loaded);
        self::assertSame(["5"], $result->refreshed);
        self::assertSame(["6"], $result->keptInUse);
        self::assertSame(["7"], $result->skipped);
    }

    public function testReloadNoticesAChangeOfTheChunkFilesOnly() : void{
        $this->makeWorld("lobby");
        $registry = $this->createRegistry();
        $registry->loadNew($this->dir);
        // A template in use is reported but not opened again, which a real provider would refuse with a database
        $inUse = static fn(string $name) : bool => true;

        self::assertSame([], $registry->reload($this->dir, $inUse)->keptInUse);

        mkdir($this->dir . "/lobby/db");
        file_put_contents($this->dir . "/lobby/db/000001.ldb", "a");
        self::assertSame(["lobby"], $registry->reload($this->dir, $inUse)->keptInUse);
    }

    public function testReloadIgnoresTheLogFilesOfTheDatabase() : void{
        $this->makeWorld("lobby");
        $registry = $this->createRegistry();
        $registry->loadNew($this->dir);

        mkdir($this->dir . "/lobby/db");
        file_put_contents($this->dir . "/lobby/db/LOG", "opened");
        file_put_contents($this->dir . "/lobby/db/LOCK", "");
        $result = $registry->reload($this->dir, static fn(string $name) : bool => true);

        self::assertSame([], $result->keptInUse);
    }

    public function testForcedReloadOpensEveryTemplateThatIsNotInUse() : void{
        $this->makeWorld("lobby");
        $this->makeWorld("arena");
        $registry = $this->createRegistry();
        $registry->loadNew($this->dir);

        $result = $registry->reload($this->dir, static fn(string $name) : bool => $name === "arena", true);

        self::assertSame(["lobby"], $result->refreshed);
        self::assertSame(["arena"], $result->keptInUse);
    }
}
