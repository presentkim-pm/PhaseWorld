<?php

declare(strict_types=1);

namespace kim\present\phaseworld\tests;

use kim\present\phaseworld\PhaseWorld;
use kim\present\phaseworld\world\PhaseProviderEntry;
use PHPUnit\Framework\TestCase;
use pocketmine\world\format\io\WorldProviderManager;

final class PhaseProviderEntryTest extends TestCase{

    public function testEnablingAgainDoesNotRegisterTheProviderTwice() : void{
        $manager = new WorldProviderManager();
        $plugin = (new \ReflectionClass(PhaseWorld::class))->newInstanceWithoutConstructor();

        self::assertTrue(PhaseProviderEntry::register($manager, $plugin));
        $entry = $manager->getProviderByName("phase");
        self::assertTrue(PhaseProviderEntry::register($manager, $plugin) === false);
        self::assertSame($entry, $manager->getProviderByName("phase"));
    }
}
