<?php

declare(strict_types=1);

namespace kim\present\phaseworld\tests;

use kim\present\phaseworld\command\ClosingNotice;
use PHPUnit\Framework\TestCase;

final class ClosingNoticeTest extends TestCase{

    public function testAMovedPlayerIsTold() : void{
        self::assertSame("phaseworld.notice.closed", ClosingNotice::keyFor(false, false, static fn() : bool => true));
    }

    public function testAPlayerWhoStaysIsNotToldTheyWereMoved() : void{
        self::assertSame("phaseworld.notice.closing", ClosingNotice::keyFor(false, false, static fn() : bool => false));
    }

    public function testTheCloserKnowsAlreadyButIsStillMoved() : void{
        $moves = 0;
        $key = ClosingNotice::keyFor(false, true, function() use (&$moves) : bool{ ++$moves; return true; });

        self::assertNull($key);
        self::assertSame(1, $moves);
    }

    public function testDisablingOnlyTellsAndMovesNobody() : void{
        $moves = 0;
        $move = function() use (&$moves) : bool{ ++$moves; return true; };

        self::assertSame("phaseworld.notice.closed.disable", ClosingNotice::keyFor(true, false, $move));
        self::assertNull(ClosingNotice::keyFor(true, true, $move));
        self::assertSame(0, $moves);
    }
}
