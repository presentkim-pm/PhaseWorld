<?php

declare(strict_types=1);

namespace kim\present\phaseworld\tests;

use kim\present\phaseworld\command\CreateLimiter;
use PHPUnit\Framework\TestCase;

final class CreateLimiterTest extends TestCase{

    public function testNothingIsLimitedByDefault() : void{
        $limiter = new CreateLimiter(0, 0.0);
        $limiter->record("a", "w1", 100.0);
        $limiter->record("a", "w2", 100.0);

        self::assertFalse($limiter->isActive());
        self::assertFalse($limiter->isOverLimit("a", static fn(string $world) : bool => true));
        self::assertSame(0.0, $limiter->getWait("a", 100.0));
    }

    public function testOnlyOpenInstancesCount() : void{
        $limiter = new CreateLimiter(2, 0.0);
        $open = ["w1" => true, "w2" => true];
        $isOpen = function(string $world) use (&$open) : bool{ return isset($open[$world]); };
        $limiter->record("a", "w1", 0.0);
        self::assertFalse($limiter->isOverLimit("a", $isOpen));
        $limiter->record("a", "w2", 0.0);
        self::assertTrue($limiter->isOverLimit("a", $isOpen));
        self::assertFalse($limiter->isOverLimit("b", $isOpen));

        unset($open["w1"]);
        self::assertFalse($limiter->isOverLimit("a", $isOpen));
    }

    public function testWaitCountsDownPerPlayer() : void{
        $limiter = new CreateLimiter(0, 30.0);
        $limiter->record("a", "w1", 100.0);

        self::assertSame(30.0, $limiter->getWait("a", 100.0));
        self::assertSame(10.0, $limiter->getWait("a", 120.0));
        self::assertSame(0.0, $limiter->getWait("a", 131.0));
        self::assertSame(0.0, $limiter->getWait("b", 100.0));
    }

    public function testFinishedWaitsAreForgotten() : void{
        $limiter = new CreateLimiter(0, 10.0);
        $limiter->record("a", "w1", 0.0);
        $limiter->record("b", "w2", 50.0);

        $until = new \ReflectionProperty($limiter, "until");
        self::assertSame(["b"], array_keys($until->getValue($limiter)));
    }
}
