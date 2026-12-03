<?php

declare(strict_types=1);

namespace kim\present\phaseworld\tests;

use kim\present\configreader\ConfigReader;
use kim\present\phaseworld\config\PhaseWorldConfig;
use PHPUnit\Framework\TestCase;

final class PhaseWorldConfigTest extends TestCase{

    /** @param array<string, mixed> $data */
    private function read(array $data, ?ConfigReader &$reader = null) : PhaseWorldConfig{
        $reader = ConfigReader::fromArray($data);
        return PhaseWorldConfig::fromReader($reader);
    }

    public function testDefaultsWhenMissing() : void{
        $config = $this->read([], $reader);

        self::assertSame(PhaseWorldConfig::DEFAULT_JOIN_FADE_MAX_WAIT, $config->joinFadeMaxWait);
        self::assertTrue($config->toast);
        self::assertTrue($config->feedbackSound);
        self::assertFalse($config->playerFeedbackToggle);
        self::assertTrue($config->firstUseHint);
        self::assertSame(0, $config->maxInstances);
        self::assertSame(0.0, $config->emptyInstanceTimeout);
        self::assertSame(0, $config->templateCacheMaxChunks);
        self::assertSame(0, $config->maxInstancesPerPlayer);
        self::assertSame(0.0, $config->createCooldown);
        self::assertSame([], $reader?->getWarnings());
    }

    public function testPlayerLimitsAreReadAndClamped() : void{
        $config = $this->read(["max-instances-per-player" => 2, "create-cooldown" => 30]);
        self::assertSame(2, $config->maxInstancesPerPlayer);
        self::assertSame(30.0, $config->createCooldown);

        $clamped = $this->read(["max-instances-per-player" => -1, "create-cooldown" => 99999], $reader);
        self::assertSame(0, $clamped->maxInstancesPerPlayer);
        self::assertSame(3600.0, $clamped->createCooldown);
        self::assertCount(2, $reader?->getWarnings() ?? []);
    }

    public function testUnknownKeysAreFoundWithTheClosestKnownOne() : void{
        $unknown = PhaseWorldConfig::findUnknownKeys([
            "toast" => true,
            "max-instance" => 3,
            "empty-instance-timeot" => 30,
            "something-else-entirely" => 1
        ]);

        self::assertSame(
            ["max-instance" => "max-instances", "empty-instance-timeot" => "empty-instance-timeout", "something-else-entirely" => null],
            $unknown
        );
        self::assertSame([], PhaseWorldConfig::findUnknownKeys(array_fill_keys(PhaseWorldConfig::KNOWN_KEYS, 1)));
    }

    public function testSummaryMentionsTheLimits() : void{
        $summary = (new PhaseWorldConfig(maxInstances: 5, emptyInstanceTimeout: 30.0, maxInstancesPerPlayer: 1))->summarize();

        self::assertStringContainsString("max-instances 5", $summary);
        self::assertStringContainsString("max-instances-per-player 1", $summary);
        self::assertStringContainsString("create-cooldown off", $summary);
        self::assertStringContainsString("empty-instance-timeout 30s", $summary);
        self::assertStringContainsString("player-feedback-toggle off", $summary);
        self::assertStringContainsString("first-use-hint on", $summary);
    }

    public function testValuesAreRead() : void{
        $config = $this->read([
            "join-fade-max-wait" => 1.5,
            "toast" => false,
            "feedback-sound" => false,
            "player-feedback-toggle" => true,
            "first-use-hint" => false,
            "max-instances" => 8,
            "empty-instance-timeout" => 90,
            "template-cache-max-chunks" => 4096
        ]);

        self::assertSame(1.5, $config->joinFadeMaxWait);
        self::assertFalse($config->toast);
        self::assertFalse($config->feedbackSound);
        self::assertTrue($config->playerFeedbackToggle);
        self::assertFalse($config->firstUseHint);
        self::assertSame(8, $config->maxInstances);
        self::assertSame(90.0, $config->emptyInstanceTimeout);
        self::assertSame(4096, $config->templateCacheMaxChunks);
    }

    public function testValueIsClampedWithWarning() : void{
        $config = $this->read(["join-fade-max-wait" => 600, "max-instances" => -3, "empty-instance-timeout" => -1], $reader);

        self::assertSame(30.0, $config->joinFadeMaxWait);
        self::assertSame(0, $config->maxInstances);
        self::assertSame(0.0, $config->emptyInstanceTimeout);
        self::assertCount(3, $reader?->getWarnings() ?? []);
    }

    public function testInvalidTypeFallsBackToDefaultWithWarning() : void{
        $config = $this->read(["join-fade-max-wait" => "soon", "toast" => "maybe", "max-instances" => "many"], $reader);

        self::assertSame(PhaseWorldConfig::DEFAULT_JOIN_FADE_MAX_WAIT, $config->joinFadeMaxWait);
        self::assertTrue($config->toast);
        self::assertSame(0, $config->maxInstances);
        self::assertCount(3, $reader?->getWarnings() ?? []);
    }

    public function testShortEmptyTimeoutIsRaisedWithWarning() : void{
        $config = $this->read(["join-fade-max-wait" => 3.0, "empty-instance-timeout" => 2], $reader);

        self::assertSame(10.0, $config->emptyInstanceTimeout);
        self::assertCount(1, $reader?->getWarnings() ?? []);
    }

    public function testEmptyTimeoutStaysAboveTheJoinWait() : void{
        $config = $this->read(["join-fade-max-wait" => 20.0, "empty-instance-timeout" => 15], $reader);

        self::assertSame(25.0, $config->emptyInstanceTimeout);
        self::assertCount(1, $reader?->getWarnings() ?? []);
    }

    public function testZeroEmptyTimeoutIsKeptWithoutWarning() : void{
        $config = $this->read(["empty-instance-timeout" => 0], $reader);

        self::assertSame(0.0, $config->emptyInstanceTimeout);
        self::assertSame([], $reader?->getWarnings());
    }
}
