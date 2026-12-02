<?php

declare(strict_types=1);

namespace kim\present\phaseworld\tests;

use kim\present\phaseworld\config\PhaseWorldConfig;
use PHPUnit\Framework\TestCase;

final class PhaseWorldConfigTest extends TestCase{

    public function testDefaultsWhenMissing() : void{
        self::assertSame(PhaseWorldConfig::DEFAULT_JOIN_FADE_MAX_WAIT, PhaseWorldConfig::fromMaxWait(null)->joinFadeMaxWait);
    }

    public function testValueIsClamped() : void{
        self::assertSame(0.0, PhaseWorldConfig::fromMaxWait(-1)->joinFadeMaxWait);
        self::assertSame(30.0, PhaseWorldConfig::fromMaxWait(600)->joinFadeMaxWait);
        self::assertSame(1.5, PhaseWorldConfig::fromMaxWait(1.5)->joinFadeMaxWait);
    }

    public function testInvalidTypeFallsBackToDefault() : void{
        self::assertSame(
            PhaseWorldConfig::DEFAULT_JOIN_FADE_MAX_WAIT,
            PhaseWorldConfig::fromMaxWait("soon")->joinFadeMaxWait
        );
    }

    public function testToastIsOnByDefault() : void{
        self::assertTrue(PhaseWorldConfig::fromMaxWait(null)->toast);
        self::assertFalse(PhaseWorldConfig::fromMaxWait(null, false)->toast);
    }
}
