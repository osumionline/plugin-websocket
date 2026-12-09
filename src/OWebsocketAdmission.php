<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use InvalidArgumentException;
use Ratchet\ConnectionInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Socket\ConnectionInterface as TcpConnection;
use SplObjectStorage;
use Throwable;

/** @internal Admission quotas and initial handshake/authentication deadlines for one server run. */
final class OWebsocketAdmission {
    /** @var SplObjectStorage<TcpConnection, array{raw: ?ConnectionInterface, ws: ?ConnectionInterface, validated: bool, timer: ?TimerInterface}> */
    private SplObjectStorage $peers;
    /** @var array<int|string, TcpConnection> */
    private array $by_id = [];
    private int $upgraded = 0;
    private int $anonymous = 0;
    private bool $stopped = false;

    /**
     * Validate settings before binding sockets or attaching the application timers.
     * Zero disables the corresponding quota or deadline independently.
     * @param array<string,mixed> $config Plugin settings.
     * @return array{max_tcp_connections:int,max_connections:int,max_unauthenticated_connections:int,handshake_timeout:float,authentication_timeout:float} Validated settings.
     * @throws InvalidArgumentException Invalid setting type or range.
     */
    public static function settings(array $config): array {
        $result = [];
        foreach (['max_tcp_connections' => 512, 'max_connections' => 256, 'max_unauthenticated_connections' => 32] as $key => $default) {
            $value = array_key_exists($key, $config) ? $config[$key] : $default;
            if (!is_int($value) || $value < 0) {
                throw new InvalidArgumentException("WebSocket $key must be a non-negative integer.");
            }
            $result[$key] = $value;
        }
        foreach (['handshake_timeout' => 10.0, 'authentication_timeout' => 30.0] as $key => $default) {
            $value = array_key_exists($key, $config) ? $config[$key] : $default;
            if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < 0) {
                throw new InvalidArgumentException("WebSocket $key must be a finite non-negative number.");
            }
            $result[$key] = (float) $value;
        }
        return $result;
    }

    /**
     * Create an empty, process-local admission registry with no scheduled work.
     * @param LoopInterface $loop Shared server loop.
     * @param array<string,mixed> $config Plugin settings.
     * @return void
     */
    public function __construct(private readonly LoopInterface $loop, array $config = []) {
        $this->limits = self::settings($config);
        $this->peers = new SplObjectStorage();
    }

    /** @var array{max_tcp_connections:int,max_connections:int,max_unauthenticated_connections:int,handshake_timeout:float,authentication_timeout:float} */
    private readonly array $limits;

    /**
     * Report occupied transport slots without exposing peer identities.
     * @return array{tcp_connections:int,upgraded_connections:int,awaiting_first_validation:int} Current quota counts.
     */
    public function getCounts(): array {
        return [
            'tcp_connections' => count($this->peers),
            'upgraded_connections' => $this->upgraded,
            'awaiting_first_validation' => $this->anonymous,
        ];
    }

    /**
     * Reserve capacity before Ratchet initializes an accepted TCP peer.
     * @param TcpConnection $peer Exact accepted transport.
     * @return bool Whether capacity was reserved.
     */
    public function accept(TcpConnection $peer): bool {
        if ($this->stopped || isset($this->peers[$peer]) || $this->full('max_tcp_connections', count($this->peers))) {
            return false;
        }
        $this->peers[$peer] = ['raw' => null, 'ws' => null, 'validated' => false, 'timer' => null];
        $peer->on('close', function () use ($peer): void { $this->forgetPeer($peer); });
        return true;
    }

    /**
     * Record the IoConnection created by Ratchet after accepting a raw transport.
     * @param TcpConnection $peer Exact TCP peer.
     * @param ConnectionInterface $raw Ratchet HTTP connection decorator.
     * @return void
     */
    public function bind(TcpConnection $peer, ConnectionInterface $raw): void {
        if (!isset($this->peers[$peer])) {
            return;
        }
        $entry = $this->peers[$peer];
        $entry['raw'] = $raw;
        $this->peers[$peer] = $entry;
        $this->by_id[$raw->resourceId] = $peer;
        $this->schedule($peer, 'handshake_timeout');
    }

    /**
     * Check both upgrade quotas before Ratchet emits HTTP 101.
     * @param ConnectionInterface $raw Ratchet HTTP connection decorator.
     * @return bool Whether the exact peer can upgrade.
     */
    public function allowsUpgrade(ConnectionInterface $raw): bool {
        $peer = $this->by_id[$raw->resourceId] ?? null;
        return !$this->stopped && $peer !== null && isset($this->peers[$peer])
            && $this->peers[$peer]['raw'] === $raw && $this->peers[$peer]['ws'] === null
            && !$this->full('max_connections', $this->upgraded)
            && !$this->full('max_unauthenticated_connections', $this->anonymous);
    }

    /**
     * Commit a successful upgrade before the application opening hook runs.
     * @param ConnectionInterface $ws Exact upgraded WebSocket decorator.
     * @return bool Whether tracking succeeded.
     */
    public function upgraded(ConnectionInterface $ws): bool {
        $peer = $this->by_id[$ws->resourceId] ?? null;
        if ($this->stopped || $peer === null || !isset($this->peers[$peer])) {
            return false;
        }
        $entry = $this->peers[$peer];
        if ($entry['ws'] !== null || !$this->allowsUpgrade($entry['raw'])) {
            return false;
        }
        $this->cancel($peer);
        $entry['ws'] = $ws;
        $entry['timer'] = null;
        $this->peers[$peer] = $entry;
        $this->upgraded++;
        $this->anonymous++;
        return $this->schedule($peer, 'authentication_timeout') && isset($this->peers[$peer]);
    }

    /**
     * Release the initial anonymous slot only after successful credential validation.
     * @param ConnectionInterface $ws Exact validated WebSocket.
     * @return void
     */
    public function validated(ConnectionInterface $ws): void {
        $peer = $this->peerFor($ws);
        if ($peer === null || $this->peers[$peer]['validated']) {
            return;
        }
        $this->cancel($peer);
        $entry = $this->peers[$peer];
        $entry['validated'] = true;
        $this->peers[$peer] = $entry;
        $this->anonymous--;
    }

    /**
     * Cancel the authentication deadline on logical removal; retain transport quotas
     * until the underlying TCP peer actually closes.
     * @param ConnectionInterface $ws Exact retired socket.
     * @return void
     */
    public function forgetSocket(ConnectionInterface $ws): void {
        $peer = $this->peerFor($ws);
        if ($peer !== null) {
            $this->cancel($peer);
        }
    }

    /**
     * Bound the physical lifetime of a rejected upgraded peer after its close frame.
     * @param ConnectionInterface $ws Exact retired socket.
     * @return void
     */
    public function closeAfterGrace(ConnectionInterface $ws): void {
        $peer = $this->peerFor($ws);
        if ($peer !== null && !$this->stopped) {
            $this->cancel($peer);
            $this->scheduleForceClose($peer);
        }
    }

    /**
     * Stop admission and cancel deadlines without affecting other loop work.
     * @return void
     */
    public function stop(): void {
        $this->stopped = true;
        foreach (iterator_to_array($this->peers, false) as $peer) {
            $this->cancel($peer);
        }
    }

    /**
     * Drop exact peer and release capacity once, ignoring stale close callbacks.
     * @param TcpConnection $peer Closed transport.
     * @return void
     */
    public function forgetPeer(TcpConnection $peer): void {
        if (!isset($this->peers[$peer])) {
            return;
        }
        $this->cancel($peer);
        $entry = $this->peers[$peer];
        if ($entry['ws'] !== null) {
            $this->upgraded--;
            if (!$entry['validated']) {
                $this->anonymous--;
            }
        }
        if ($entry['raw'] !== null && ($this->by_id[$entry['raw']->resourceId] ?? null) === $peer) {
            unset($this->by_id[$entry['raw']->resourceId]);
        }
        unset($this->peers[$peer]);
    }

    /**
     * Resolve a socket by object identity, not merely its reusable ID.
     * @param ConnectionInterface $ws Exact WebSocket.
     * @return TcpConnection|null Owning live peer.
     */
    private function peerFor(ConnectionInterface $ws): ?TcpConnection {
        $peer = $this->by_id[$ws->resourceId] ?? null;
        return $peer !== null && isset($this->peers[$peer]) && $this->peers[$peer]['ws'] === $ws ? $peer : null;
    }

    /**
     * Test a quota, treating zero as unlimited.
     * @param string $key Quota key.
     * @param int $count Current occupation.
     * @return bool Whether no capacity remains.
     */
    private function full(string $key, int $count): bool {
        return $this->limits[$key] !== 0 && $count >= $this->limits[$key];
    }

    /**
     * Install one phase deadline; only the exact current timer may expire a peer.
     * @param TcpConnection $peer Exact transport.
     * @param string $phase Timeout setting and reason.
     * @return bool Whether the deadline was installed or disabled.
     */
    private function schedule(TcpConnection $peer, string $phase): bool {
        if ($this->limits[$phase] === 0.0) {
            return true;
        }
        try {
            $timer = $this->loop->addTimer($this->limits[$phase], function (TimerInterface $timer) use ($peer, $phase): void {
                if ($this->stopped || !isset($this->peers[$peer]) || $this->peers[$peer]['timer'] !== $timer) {
                    return;
                }
                $entry = $this->peers[$peer];
                $entry['timer'] = null;
                $this->peers[$peer] = $entry;
                OWebsocket::debug('admission_timeout', 'WebSocket admission deadline expired.');
                if ($phase === 'authentication_timeout' && $entry['ws'] !== null) {
                    // Request a protocol close first; the raw TCP slot stays reserved
                    // until close, with a bounded forced-close fallback.
                    OWebsocket::authenticationTimeoutConnectionObject($entry['ws']);
                    if (isset($this->peers[$peer])) {
                        $this->scheduleForceClose($peer);
                    }
                } else {
                    $this->forceClose($peer);
                }
            });
            $entry = $this->peers[$peer];
            $entry['timer'] = $timer;
            $this->peers[$peer] = $entry;
            return true;
        } catch (Throwable) {
            OWebsocketLogger::write('error', 'admission_timer_failed', 'Admission timer failed.');
            $this->forceClose($peer);
            return false;
        }
    }

    /**
     * Give an expired WebSocket a bounded opportunity to flush its close frame.
     * @param TcpConnection $peer Exact transport.
     * @return void
     */
    private function scheduleForceClose(TcpConnection $peer): void {
        if ($this->stopped) {
            return;
        }
        try {
            $timer = $this->loop->addTimer(1.0, function (TimerInterface $timer) use ($peer): void {
                if (!$this->stopped && isset($this->peers[$peer]) && $this->peers[$peer]['timer'] === $timer) {
                    $this->forceClose($peer);
                }
            });
            $entry = $this->peers[$peer];
            $entry['timer'] = $timer;
            $this->peers[$peer] = $entry;
        } catch (Throwable) {
            OWebsocketLogger::write('error', 'admission_timer_failed', 'Admission timer failed.');
            $this->forceClose($peer);
        }
    }

    /**
     * Cancel and clear an owned deadline.
     * @param TcpConnection $peer Tracked transport.
     * @return void
     */
    private function cancel(TcpConnection $peer): void {
        $entry = $this->peers[$peer];
        if ($entry['timer'] !== null) {
            $this->loop->cancelTimer($entry['timer']);
            $entry['timer'] = null;
            $this->peers[$peer] = $entry;
        }
    }

    /**
     * Force-close a peer; retain its quota if transport closure fails.
     * @param TcpConnection $peer Exact transport.
     * @return void
     */
    private function forceClose(TcpConnection $peer): void {
        try {
            $peer->close();
        } catch (Throwable) {
            OWebsocketLogger::write('error', 'tcp_close_failed', 'TCP transport close failed during admission.');
        }
    }
}
