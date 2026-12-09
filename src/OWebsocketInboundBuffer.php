<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use Closure;
use Ratchet\RFC6455\Messaging\CloseFrameChecker;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\FrameInterface;
use Ratchet\RFC6455\Messaging\MessageBuffer;
use Ratchet\RFC6455\Messaging\MessageInterface;

/** @internal Configure RFC6455's existing parser and interrupt a rejected chunk. */
final class OWebsocketInboundBuffer extends MessageBuffer {
    /**
     * Use native payload bounds and the existing protocol implementation.
     * @param OWebsocketInboundLimits $limits Per-connection inbound policy.
     * @param Closure():bool $active Whether the exact socket can still receive input.
     * @param callable(string):void $message Application message callback.
     * @param callable(FrameInterface):void $control Protocol control callback.
     * @return void
     */
    public function __construct(private readonly OWebsocketInboundLimits $limits, private readonly Closure $active, callable $message, callable $control) {
        parent::__construct(new CloseFrameChecker(), function (MessageInterface $decoded) use ($message): void {
            $this->ensureActive();
            $this->limits->consumeMessage(hrtime(true) / 1e9);
            $message($decoded->getPayload());
            $this->ensureActive();
        }, function (FrameInterface $frame) use ($control): void {
            $this->ensureActive();
            $control($frame);
            $this->ensureActive();
        }, true, null, $limits->bufferBytes(), $limits->frameBytes());
    }

    /**
     * Account for the frame before RFC6455 adds it to the reconstructed message.
     * @param FrameInterface $frame Parsed frame (still subject to native validation).
     * @return FrameInterface Frame checked by RFC6455.
     */
    public function frameCheck(FrameInterface $frame) {
        $this->ensureActive();
        $this->limits->consumeFrame($frame->getOpcode(), $frame->isFinal(), $frame->getPayloadLength(), hrtime(true) / 1e9);
        return parent::frameCheck($frame);
    }

    /**
     * Convert native size rejections into an immediate, connection-local policy close.
     * Other protocol errors retain RFC6455's existing behavior.
     * @param int $code Protocol close code.
     * @param string $reason Native protocol reason.
     * @return FrameInterface Close frame for non-size protocol failures.
     */
    public function newCloseFrame($code, $reason = '') {
        if ($code === Frame::CLOSE_TOO_BIG) {
            throw new OWebsocketInboundViolation('message_too_large', 1009);
        }
        return parent::newCloseFrame($code, $reason);
    }

    /**
     * Stop decoding coalesced frames if a previous callback removed or closed the socket.
     * @return void
     */
    private function ensureActive(): void {
        if (!(($this->active)())) {
            throw new OWebsocketInboundViolation('inactive_connection', 0);
        }
    }
}
