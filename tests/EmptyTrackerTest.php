<?php

declare(strict_types=1);

namespace kim\present\phaseworld\tests;

use kim\present\phaseworld\instance\EmptyTracker;
use PHPUnit\Framework\TestCase;

final class EmptyTrackerTest extends TestCase{

    public function testExpiresAfterTheTimeoutOfBeingEmpty() : void{
        $tracker = new EmptyTracker(100);
        $tracker->begin("a", 0);

        self::assertFalse($tracker->isExpired("a", true, 99));
        self::assertTrue($tracker->isExpired("a", true, 100));
    }

    public function testAPlayerResetsTheCount() : void{
        $tracker = new EmptyTracker(100);
        $tracker->begin("a", 0);

        self::assertFalse($tracker->isExpired("a", false, 90));
        self::assertSame(0, $tracker->count());
        self::assertFalse($tracker->isExpired("a", true, 150));
    }

    public function testRestartDoesNotBringBackAClosedInstance() : void{
        $tracker = new EmptyTracker(100);
        $tracker->begin("a", 0);
        $tracker->forget("a");

        // This is what happens after a successful close: nothing may be left behind
        $tracker->restart("a", 200);

        self::assertSame(0, $tracker->count());
    }

    public function testRestartWaitsForAnotherTimeout() : void{
        $tracker = new EmptyTracker(100);
        $tracker->begin("a", 0);
        $tracker->restart("a", 200);

        self::assertFalse($tracker->isExpired("a", true, 250));
        self::assertTrue($tracker->isExpired("a", true, 300));
    }
}
