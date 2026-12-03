<?php

declare(strict_types=1);

namespace kim\present\phaseworld\tests;

use kim\present\phaseworld\instance\InstanceManager;
use kim\present\phaseworld\template\TemplateRegistry;
use kim\present\phaseworld\world\PhaseProviderEntry;
use PHPUnit\Framework\TestCase;
use pocketmine\world\format\io\WorldProviderManager;

final class PhaseProviderEntryTest extends TestCase{

    public function testEnablingAgainDoesNotRegisterTheProviderTwice() : void{
        $manager = new WorldProviderManager();
        $templates = (new \ReflectionClass(TemplateRegistry::class))->newInstanceWithoutConstructor();
        $instances = (new \ReflectionClass(InstanceManager::class))->newInstanceWithoutConstructor();

        self::assertTrue(PhaseProviderEntry::register($manager, $templates, $instances));
        $entry = $manager->getProviderByName("phase");
        self::assertTrue(PhaseProviderEntry::register($manager, $templates, $instances) === false);
        self::assertSame($entry, $manager->getProviderByName("phase"));
    }
}
