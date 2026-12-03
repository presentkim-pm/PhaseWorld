<?php

declare(strict_types=1);

namespace kim\present\phaseworld\tests;

use kim\present\phaseworld\world\InstanceName;
use PHPUnit\Framework\TestCase;

final class InstanceNameTest extends TestCase{

    public function testTemplateNamesAreCaseInsensitive() : void{
        self::assertSame("lobby", InstanceName::normalizeTemplate("Lobby"));
    }

    public function testTemplateNameValidation() : void{
        self::assertTrue(InstanceName::isValidTemplateName("lobby"));
        self::assertTrue(InstanceName::isValidTemplateName("sky wars-2"));
        self::assertFalse(InstanceName::isValidTemplateName(""));
        self::assertFalse(InstanceName::isValidTemplateName("lobby#2"));
    }

    public function testGeneratedNameIsSplitBackIntoTemplateAndId() : void{
        $name = InstanceName::generate("Lobby");

        self::assertTrue(InstanceName::isGenerated($name));
        $parts = InstanceName::split($name);
        self::assertNotNull($parts);
        self::assertSame("lobby", $parts[0]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $parts[1]);
        self::assertNotSame($name, InstanceName::generate("Lobby"));
    }

    public function testSplitUsesTheLastSeparator() : void{
        self::assertSame(["a#b", "0123456789ab"], InstanceName::split("a#b#0123456789ab"));
        self::assertSame("a#b", InstanceName::getTemplateName("A#b#0123456789ab"));
    }

    public function testSplitIgnoresTheWorldDirectory() : void{
        self::assertSame(["lobby", "0123456789ab"], InstanceName::split(".phase_instance/lobby#0123456789ab"));
    }

    public function testSplitRejectsNamesWithoutTemplateOrId() : void{
        self::assertNull(InstanceName::split("lobby"));
        self::assertNull(InstanceName::split("#0123456789ab"));
        self::assertNull(InstanceName::split("lobby#"));
        self::assertNull(InstanceName::getTemplateName("lobby"));
    }

    public function testOnlyGeneratedFolderNamesAreStale() : void{
        self::assertTrue(InstanceName::isGenerated("lobby#0123456789ab"));
        self::assertFalse(InstanceName::isGenerated("lobby"));
        self::assertFalse(InstanceName::isGenerated("lobby#1234"));
        self::assertFalse(InstanceName::isGenerated("lobby#0123456789AB"));
        self::assertFalse(InstanceName::isGenerated("lo#bby#0123456789ab"));
        self::assertFalse(InstanceName::isGenerated("#0123456789ab"));
    }
}
