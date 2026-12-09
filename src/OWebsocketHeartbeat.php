<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use InvalidArgumentException;
use Ratchet\ConnectionInterface;
use Ratchet\RFC6455\Messaging\Frame;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use SplObjectStorage;
use Throwable;

/** @internal Protocol heartbeat with at most one owned timer per upgraded socket. */
final class OWebsocketHeartbeat {
    private const DEFAULT_INTERVAL = 30.0;
    private const DEFAULT_TIMEOUT = 60.0;
    /** @var SplObjectStorage<ConnectionInterface, array{timer: TimerInterface, payload: ?string}> */
    private SplObjectStorage $peers;
    private bool $stopped = false;

    /**
     * Read heartbeat settings before binding sockets or attaching application timers.
     * @param array<string, mixed> $config Plugin settings.
     * @throws InvalidArgumentException If a value is invalid.
     * @return array{interval: float, timeout: float} Intervals in seconds.
     */
    public static function settings(array $config): array {
        return [
            'interval' => self::seconds($config, 'heartbeat_interval', self::DEFAULT_INTERVAL, true),
            'timeout' => self::seconds($config, 'heartbeat_timeout', self::DEFAULT_TIMEOUT, false)
        ];
    }

    /**
     * Parse a finite numeric value without silently accepting invalid settings.
     * @param array<string, mixed> $config Plugin settings.
     * @param string $key Setting name.
     * @param float $default Default seconds.
     * @param bool $allow_zero Whether zero is allowed (disabled interval).
     * @return float Validated seconds.
     */
    private static function seconds(array $config, string $key, float $default, bool $allow_zero): float {
        if (!array_key_exists($key, $config)) {
            return $default;
        }
        $value = $config[$key];
        if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value)) {
            throw new InvalidArgumentException('WebSocket ' . $key . ' must be numeric.');
        }
        $seconds = (float) $value;
        if (!is_finite($seconds) || $seconds < 0.0 || (!$allow_zero && $seconds === 0.0)) {
            throw new InvalidArgumentException('Invalid WebSocket ' . $key . '.');
        }
        return $seconds;
    }

    /**
     * Create an idle heartbeat on the same loop as the transport.
     * @param LoopInterface $loop Shared event loop.
     * @param float $interval Seconds from upgrade or matching pong to next ping; zero disables.
     * @param float $timeout Seconds allowed for a matching pong after ping.
     * @throws InvalidArgumentException If intervals are invalid.
     * @return void
     */
    public function __construct(private readonly LoopInterface $loop, private readonly float $interval = self::DEFAULT_INTERVAL, private readonly float $timeout = self::DEFAULT_TIMEOUT) {
        self::settings(['heartbeat_interval' => $interval, 'heartbeat_timeout' => $timeout]);
        $this->peers = new SplObjectStorage();
    }

    /**
     * Begin monitoring an upgraded, still registered socket. Duplicate opens are harmless.
     * @param ConnectionInterface $peer Exact WebSocket connection.
     * @return void
     */
    public function track(ConnectionInterface $peer): void {
        if ($this->stopped || $this->interval === 0.0 || isset($this->peers[$peer]) || !OWebsocket::isRegisteredConnection($peer)) {
            return;
        }
        $this->schedulePing($peer);
    }

    /**
     * Forget a socket and cancel its current timer, regardless of its phase.
     * @param ConnectionInterface $peer Exact WebSocket connection.
     * @return void
     */
    public function forget(ConnectionInterface $peer): void {
        if (!isset($this->peers[$peer])) {
            return;
        }
        $entry = $this->peers[$peer];
        unset($this->peers[$peer]);
        $this->loop->cancelTimer($entry['timer']);
    }

    /**
     * Accept only the pong matching this socket's outstanding ping. Unsolicited,
     * incorrect or repeated pongs cannot postpone a timeout.
     * @param ConnectionInterface $peer Exact WebSocket connection.
     * @param string $payload Pong payload.
     * @return void
     */
    public function pong(ConnectionInterface $peer, string $payload): void {
        if (!isset($this->peers[$peer])) {
            return;
        }
        $entry = $this->peers[$peer];
        if ($entry['payload'] === null || $entry['payload'] !== $payload) {
            return;
        }
        $this->forget($peer);
        $this->track($peer);
    }

    /**
     * Stop monitoring permanently for this server run; cancel only owned timers.
     * @return void
     */
    public function stop(): void {
        $this->stopped = true;
        foreach (iterator_to_array($this->peers, false) as $peer) {
            $this->forget($peer);
        }
    }

    /**
     * Schedule the next ping. No timer is created for a server without peers.
     * @param ConnectionInterface $peer Live WebSocket connection.
     * @return void
     */
    private function schedulePing(ConnectionInterface $peer): void {
        try {
            $timer = $this->loop->addTimer($this->interval, function (TimerInterface $timer) use ($peer): void {
                $this->sendPing($peer, $timer);
            });
            $this->peers[$peer] = ['timer' => $timer, 'payload' => null];
        } catch (Throwable) {
            $this->fail($peer);
        }
    }

    /**
     * Replace the ping timer by a pong deadline before sending a Ratchet control frame.
     * @param ConnectionInterface $peer Exact WebSocket connection.
     * @param TimerInterface $timer Timer that fired.
     * @return void
     */
    private function sendPing(ConnectionInterface $peer, TimerInterface $timer): void {
        if (!$this->isCurrent($peer, $timer)) {
            return;
        }
        // The one-shot timer is already executing; no cancellation is needed.
        unset($this->peers[$peer]);
        if (!OWebsocket::isRegisteredConnection($peer) || $this->stopped) {
            return;
        }
        try {
            $payload = bin2hex(random_bytes(16));
            $deadline = $this->loop->addTimer($this->timeout, function (TimerInterface $timer) use ($peer): void {
                $this->expire($peer, $timer);
            });
            $this->peers[$peer] = ['timer' => $deadline, 'payload' => $payload];
            $peer->send(new Frame($payload, true, Frame::OP_PING));
        } catch (Throwable) {
            $this->fail($peer);
        }
    }

    /**
     * Verify object identity of the current timer, ignoring any stale callback.
     * @param ConnectionInterface $peer Exact WebSocket connection.
     * @param TimerInterface $timer Fired timer.
     * @return bool Whether the timer is still the current one for this peer.
     */
    private function isCurrent(ConnectionInterface $peer, TimerInterface $timer): bool {
        return isset($this->peers[$peer]) && $this->peers[$peer]['timer'] === $timer;
    }

    /**
     * Remove an unresponsive socket and request its closure without revoking its token.
     * @param ConnectionInterface $peer Exact WebSocket connection.
     * @param TimerInterface $timer Pong deadline that fired.
     * @return void
     */
    private function expire(ConnectionInterface $peer, TimerInterface $timer): void {
        if (!$this->isCurrent($peer, $timer)) {
            return;
        }
        unset($this->peers[$peer]);
        OWebsocket::timeoutConnectionObject($peer);
    }

    /**
     * Isolate heartbeat scheduling or transport failures and remove the affected socket.
     * @param ConnectionInterface $peer Exact WebSocket connection.
     * @return void
     */
    private function fail(ConnectionInterface $peer): void {
        $this->forget($peer);
        try {
            error_log('[OWebsocket] Heartbeat transport or timer failed.');
        } catch (Throwable) {
            // Logging must not interrupt cleanup.
        }
        OWebsocket::closeConnectionObject($peer);
    }
}
