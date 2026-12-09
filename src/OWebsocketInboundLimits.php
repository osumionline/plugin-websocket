<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use InvalidArgumentException;

/** @internal Connection-local counters and monotonic token buckets; no timers. */
final class OWebsocketInboundLimits {
    private readonly array $limits;
    private int $bytes = 0;
    private int $frames = 0;
    private float $message_tokens = 0.0;
    private float $frame_tokens = 0.0;
    private ?float $message_time = null;
    private ?float $frame_time = null;

    /**
     * Validate the inbound policy before binding the listener. Zero disables a control.
     * A nonzero size must allow any legal protocol control frame (125 bytes).
     * @param array<string,mixed> $config Plugin settings.
     * @return array{max_message_bytes:int,max_messages_per_second:int,max_frames_per_second:int,max_frames_per_message:int} Validated settings.
     * @throws InvalidArgumentException Invalid configuration.
     */
    public static function settings(array $config): array {
        $result = [];
        foreach (['max_message_bytes' => 65536, 'max_messages_per_second' => 20,
            'max_frames_per_second' => 100, 'max_frames_per_message' => 128] as $key => $default) {
            $value = array_key_exists($key, $config) ? $config[$key] : $default;
            if (!is_int($value) || $value < 0 || ($key === 'max_message_bytes' && $value !== 0 && ($value < 125 || $value > PHP_INT_MAX - 125))) {
                throw new InvalidArgumentException("Invalid WebSocket $key setting.");
            }
            $result[$key] = $value;
        }
        return $result;
    }

    /**
     * Create fresh counters for a single upgraded socket.
     * @param array<string,mixed> $config Inbound configuration.
     * @return void
     */
    public function __construct(array $config = []) {
        $this->limits = self::settings($config);
    }

    /**
     * Get the maximum data payload of a frame, or zero for no configured limit.
     * @return int Frame byte limit.
     */
    public function frameBytes(): int {
        return $this->limits['max_message_bytes'];
    }

    /**
     * Native RFC6455 also counts an interleaved control frame against the ongoing
     * message. Allow 125 extra bytes there, then enforce the exact data limit
     * in consumeFrame() before the frame is appended to the message.
     * @return int Native aggregate byte bound (zero disables).
     */
    public function bufferBytes(): int {
        $limit = $this->frameBytes();
        return $limit === 0 ? 0 : $limit + 125;
    }

    /**
     * Count all received frames, including control frames. Count only data
     * frames toward the current message's size and fragment limit.
     * Ratchet retains responsibility for validating opcodes, masking and order.
     * @param int $opcode Frame opcode.
     * @param bool $final FIN bit.
     * @param int $length Declared payload bytes of the frame.
     * @param float $now Monotonic seconds.
     * @throws OWebsocketInboundViolation Inbound policy exceeded.
     * @return void
     */
    public function consumeFrame(int $opcode, bool $final, int $length, float $now): void {
        if (!$this->consume($this->limits['max_frames_per_second'], $this->frame_tokens, $this->frame_time, $now)) {
            throw new OWebsocketInboundViolation('frame_rate_limit', 1008);
        }
        if ($opcode > 2) {
            return;
        }
        $size = $this->frameBytes();
        if ($size !== 0 && ($length > $size || $this->bytes > $size - $length)) {
            throw new OWebsocketInboundViolation('message_too_large', 1009);
        }
        $fragments = $this->limits['max_frames_per_message'];
        if ($fragments !== 0 && $this->frames >= $fragments) {
            throw new OWebsocketInboundViolation('message_fragment_limit', 1008);
        }
        // Avoid unbounded counters when their controls are explicitly disabled.
        if ($size !== 0) {
            $this->bytes += $length;
        }
        if ($fragments !== 0) {
            $this->frames++;
        }
        if ($final) {
            $this->bytes = 0;
            $this->frames = 0;
        }
    }

    /**
     * Charge a reconstructed application message before JSON parsing or dispatch.
     * @param float $now Monotonic seconds.
     * @throws OWebsocketInboundViolation Message rate exceeded.
     * @return void
     */
    public function consumeMessage(float $now): void {
        if (!$this->consume($this->limits['max_messages_per_second'], $this->message_tokens, $this->message_time, $now)) {
            throw new OWebsocketInboundViolation('message_rate_limit', 1008);
        }
    }

    /**
     * Consume one token; refill continuously, never above one second's capacity.
     * @param int $rate Tokens per second and maximum burst; zero disables.
     * @param float $tokens Remaining tokens.
     * @param float|null $last Last monotonic timestamp.
     * @param float $now Current monotonic timestamp.
     * @return bool Whether a token was available.
     */
    private function consume(int $rate, float &$tokens, ?float &$last, float $now): bool {
        if ($rate === 0) {
            return true;
        }
        if ($last === null) {
            $tokens = (float) $rate;
            $last = $now;
        } elseif ($now > $last) {
            $tokens = min((float) $rate, $tokens + ($now - $last) * $rate);
            $last = $now;
        }
        if ($tokens < 1.0) {
            return false;
        }
        $tokens -= 1.0;
        return true;
    }
}
