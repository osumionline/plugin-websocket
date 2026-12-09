<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use InvalidArgumentException;
use Osumi\OsumiFramework\Plugins\OWebsocketInboundLimits;
use Osumi\OsumiFramework\Plugins\OWebsocketInboundViolation;
use PHPUnit\Framework\TestCase;

/** Deterministic limits independent of wall clock, loop and network timing. */
final class OWebsocketInboundLimitsTest extends TestCase {
    /**
     * Assert the stable reason and protocol status without relying on exception messages.
     * @param callable():void $operation Operation expected to fail.
     * @param string $reason Stable policy reason.
     * @param int $code Protocol close code.
     * @return void
     */
    private function assertViolation(callable $operation, string $reason, int $code): void {
        try {
            $operation();
        } catch (OWebsocketInboundViolation $e) {
            self::assertSame($reason, $e->reason);
            self::assertSame($code, $e->close_code);
            return;
        }
        self::fail('Expected inbound policy violation.');
    }

    /**
     * Defaults are finite; control frames have bounded headroom in the native parser.
     * @return void
     */
    public function testSettings(): void {
        self::assertSame(['max_message_bytes' => 65536, 'max_messages_per_second' => 20,
            'max_frames_per_second' => 100, 'max_frames_per_message' => 128], OWebsocketInboundLimits::settings([]));
        $limits = new OWebsocketInboundLimits();
        self::assertSame(65536, $limits->frameBytes());
        self::assertSame(65661, $limits->bufferBytes());
        self::assertSame(0, (new OWebsocketInboundLimits(['max_message_bytes' => 0]))->bufferBytes());
    }

    /**
     * Reject invalid types, negative values and size ranges before startup.
     * @return void
     */
    public function testInvalidSettings(): void {
        foreach ([['max_message_bytes' => 124], ['max_message_bytes' => PHP_INT_MAX],
            ['max_message_bytes' => '65536'], ['max_messages_per_second' => -1],
            ['max_frames_per_second' => 1.5], ['max_frames_per_message' => null],
            ['max_frames_per_message' => true]] as $config) {
            $rejected = false;
            try {
                OWebsocketInboundLimits::settings($config);
            } catch (InvalidArgumentException) {
                $rejected = true;
            }
            self::assertTrue($rejected);
        }
    }

    /**
     * Exactly the configured number of bytes is legal; the next byte is not.
     * @return void
     */
    public function testSingleFrameByteBoundary(): void {
        $limits = new OWebsocketInboundLimits(['max_message_bytes' => 256]);
        $limits->consumeFrame(1, true, 256, 1.0);
        $limits->consumeMessage(1.0);
        $this->assertViolation(fn () => $limits->consumeFrame(1, true, 257, 1.0), 'message_too_large', 1009);
    }

    /**
     * Count data fragments cumulatively, reset on FIN, and exclude control payloads.
     * @return void
     */
    public function testFragmentedMessageByteBoundaryAndControlFrames(): void {
        $limits = new OWebsocketInboundLimits(['max_message_bytes' => 256]);
        $limits->consumeFrame(1, false, 128, 1.0);
        $limits->consumeFrame(9, true, 125, 1.0);
        $limits->consumeFrame(0, true, 128, 1.0);
        $limits->consumeMessage(1.0);
        $limits->consumeFrame(1, false, 256, 1.0);
        $limits->consumeFrame(10, true, 125, 1.0);
        $this->assertViolation(fn () => $limits->consumeFrame(0, true, 1, 1.0), 'message_too_large', 1009);
    }

    /**
     * Refill continuously; no fixed-window double burst or accumulating idle credit.
     * @return void
     */
    public function testMessageTokenBucket(): void {
        $limits = new OWebsocketInboundLimits(['max_messages_per_second' => 2]);
        $limits->consumeMessage(10.0);
        $limits->consumeMessage(10.0);
        $this->assertViolation(fn () => $limits->consumeMessage(10.25), 'message_rate_limit', 1008);
        $limits->consumeMessage(10.5);
        $this->assertViolation(fn () => $limits->consumeMessage(10.5), 'message_rate_limit', 1008);
        $limits->consumeMessage(100.0);
        $limits->consumeMessage(100.0);
        $this->assertViolation(fn () => $limits->consumeMessage(100.0), 'message_rate_limit', 1008);
    }

    /**
     * Control and continuation frames have their own rate budget.
     * @return void
     */
    public function testFrameRateIncludesControlAndContinuation(): void {
        $limits = new OWebsocketInboundLimits(['max_frames_per_second' => 3, 'max_messages_per_second' => 0]);
        $limits->consumeFrame(1, false, 0, 0.0);
        $limits->consumeFrame(9, true, 1, 0.0);
        $limits->consumeFrame(0, false, 0, 0.0);
        $this->assertViolation(fn () => $limits->consumeFrame(10, true, 0, 0.0), 'frame_rate_limit', 1008);
        $limits->consumeFrame(0, true, 1, 1.0);
    }

    /**
     * Empty fragments are not free: they retain native message objects in memory.
     * @return void
     */
    public function testFragmentBudgetCountsEmptyDataFrames(): void {
        $limits = new OWebsocketInboundLimits(['max_frames_per_message' => 2]);
        $limits->consumeFrame(1, false, 0, 0.0);
        $limits->consumeFrame(0, true, 0, 1.0);
        $limits->consumeFrame(1, false, 0, 2.0);
        $limits->consumeFrame(0, false, 0, 3.0);
        $this->assertViolation(fn () => $limits->consumeFrame(0, true, 0, 4.0), 'message_fragment_limit', 1008);
    }

    /**
     * Per-connection limits are independent, and zero explicitly disables a control.
     * @return void
     */
    public function testDisabledAndIndependentLimits(): void {
        $first = new OWebsocketInboundLimits(['max_messages_per_second' => 1]);
        $second = new OWebsocketInboundLimits(['max_messages_per_second' => 1]);
        $first->consumeMessage(1.0);
        $second->consumeMessage(1.0);
        $this->assertViolation(fn () => $first->consumeMessage(1.0), 'message_rate_limit', 1008);
        $disabled = new OWebsocketInboundLimits(array_fill_keys(array_keys(OWebsocketInboundLimits::settings([])), 0));
        for ($i = 0; $i < 300; $i++) {
            $disabled->consumeFrame($i === 0 ? 1 : 0, false, 65537, 1.0);
            $disabled->consumeMessage(1.0);
        }
        self::assertSame(0, $disabled->frameBytes());
    }
}
