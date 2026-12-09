<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use Closure;
use InvalidArgumentException;
use Ratchet\ConnectionInterface;
use Ratchet\Http\HttpServer;
use Ratchet\Http\Router;
use Ratchet\Server\IoServer;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Socket\ConnectionInterface as TcpConnection;
use React\Socket\SocketServer;
use SplObjectStorage;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/** @internal Owns the transport resources of one server run. */
final class OWebsocketServer {
    private const SHUTDOWN_GRACE_SECONDS = 1.0;

    private SocketServer $socket;
    private IoServer $server;
    private OWebsocketHeartbeat $heartbeat;
    private OWebsocketAdmission $admission;
    /** @var SplObjectStorage<TcpConnection, null> */
    private SplObjectStorage $peers;
    /** @var array<int, Closure> */
    private array $signals = [];
    private ?TimerInterface $shutdown_timer = null;
    private bool $accepting = true;
    private bool $draining = false;

    /**
     * Build the HTTP router, WebSocket handler and TCP listener on one event loop.
     * The host is the HTTP routing host, not the bind address.
     * @param string $host HTTP host accepted by the route.
     * @param int $port TCP port; zero requests an ephemeral port.
     * @param string $path WebSocket endpoint path.
     * @param string $bind_address IPv4 or IPv6 address to listen on.
     * @param LoopInterface $loop Event loop shared by all server components.
     * @param float $heartbeat_interval Seconds until next ping; zero disables.
     * @param float $heartbeat_timeout Seconds allowed for a pong.
     * @param OWebsocketOriginPolicy|null $origin_policy Validated upgrade policy; null denies all origins.
     * @param array<string,mixed> $limits Admission configuration.
     * @param array<string,mixed> $inbound_limits Inbound message configuration.
     * @throws InvalidArgumentException If listening or heartbeat configuration is invalid.
     * @return void
     */
    public function __construct(string $host, int $port, string $path, string $bind_address, private readonly LoopInterface $loop, float $heartbeat_interval = 30.0, float $heartbeat_timeout = 60.0, ?OWebsocketOriginPolicy $origin_policy = null, array $limits = [], array $inbound_limits = []) {
        if ($port < 0 || $port > 65535) {
            throw new InvalidArgumentException('WebSocket port must be between 0 and 65535.');
        }
        if (filter_var($bind_address, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('WebSocket bind_address must be an IPv4 or IPv6 address.');
        }
        $this->peers = new SplObjectStorage();
        $this->heartbeat = new OWebsocketHeartbeat($loop, $heartbeat_interval, $heartbeat_timeout);
        $this->admission = new OWebsocketAdmission($loop, $limits);
        $ws = new OWebsocketHeartbeatServer($this->heartbeat, $origin_policy ?? OWebsocketOriginPolicy::fromConfig([]), $this->admission, $inbound_limits);
        $routes = new RouteCollection();
        // Keep host/path/GET routing independent of the Origin upgrade policy.
        $routes->add('websocket', new Route($path, ['_controller' => $ws], [], [], $host, [], ['GET']));
        $http = new HttpServer(new Router(new UrlMatcher($routes, new RequestContext())));
        $address = str_contains($bind_address, ':') ? '[' . $bind_address . ']' : $bind_address;
        $this->socket = new SocketServer($address . ':' . $port, [], $loop);

        try {
            // Admit raw peers before attaching the Ratchet HTTP parser.
            $this->server = new OWebsocketIoServer($http, $this->socket, $loop, $this->admission, $this->trackPeer(...));
        } catch (Throwable $e) {
            $this->release();
            throw $e;
        }
    }

    /**
     * Track a raw TCP connection until it closes, regardless of upgrade status.
     * @param TcpConnection $peer TCP transport.
     * @return void
     */
    private function trackPeer(TcpConnection $peer): void {
        $this->peers[$peer] = null;
        $peer->on('close', function () use ($peer): void {
            unset($this->peers[$peer]);
            if ($this->draining && count($this->peers) === 0) {
                $this->loop->stop();
            }
        });
    }

    /**
     * Return the actual bound TCP address, including an assigned ephemeral port.
     * @return string|null Listening address, or null if no longer listening.
     */
    public function getAddress(): ?string {
        return $this->socket->getAddress();
    }

    /**
     * Install optional CLI signal listeners when the platform and loop support them.
     * @param callable(): void $callback Stop request callback.
     * @return void
     */
    public function installSignals(callable $callback): void {
        if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY === 'Windows' || !function_exists('pcntl_signal') || !defined('SIGTERM') || !defined('SIGINT')) {
            return;
        }
        try {
            foreach ([SIGTERM, SIGINT] as $signal) {
                $listener = static function () use ($callback): void { $callback(); };
                $this->loop->addSignal($signal, $listener);
                $this->signals[$signal] = $listener;
            }
        } catch (\BadMethodCallException) {
            // Some event-loop implementations do not support signal handling.
            $this->removeSignals();
        }
    }

    /**
     * Remove only signal listeners installed by this server.
     * @return void
     */
    private function removeSignals(): void {
        foreach ($this->signals as $signal => $listener) {
            $this->loop->removeSignal($signal, $listener);
        }
        $this->signals = [];
    }

    /**
     * Stop accepting new peers and cancel all owned heartbeat timers.
     * @return void
     */
    public function stopAccepting(): void {
        if ($this->accepting) {
            $this->accepting = false;
            $this->socket->close();
        }
        $this->heartbeat->stop();
        $this->admission->stop();
    }

    /**
     * Cancel heartbeat monitoring as soon as the facade unregisters a socket.
     * @param ConnectionInterface $peer Exact WebSocket connection.
     * @return void
     */
    public function forgetHeartbeat(ConnectionInterface $peer): void {
        $this->heartbeat->forget($peer);
        $this->admission->forgetSocket($peer);
    }

    /**
     * Return transport admission counts, including sockets still closing.
     * @return array{tcp_connections:int,upgraded_connections:int,awaiting_first_validation:int} Current quotas.
     */
    public function getAdmissionCounts(): array {
        return $this->admission->getCounts();
    }

    /**
     * Release the initial authentication deadline after successful validation.
     * @param ConnectionInterface $peer Exact validated socket.
     * @return void
     */
    public function markValidated(ConnectionInterface $peer): void {
        $this->admission->validated($peer);
    }

    /**
     * Drain pending TCP writes after WebSocket close requests. Force-close after
     * a bounded grace period, including clients that never upgraded to WebSocket.
     * @return void
     */
    public function drainAndStop(): void {
        if ($this->draining) {
            return;
        }
        $this->draining = true;
        foreach (iterator_to_array($this->peers, false) as $peer) {
            try {
                $peer->end();
            } catch (Throwable) {
                $this->forceClose($peer);
            }
        }
        if (count($this->peers) === 0) {
            $this->loop->stop();
            return;
        }
        $this->shutdown_timer = $this->loop->addTimer(self::SHUTDOWN_GRACE_SECONDS, function (): void {
            $this->shutdown_timer = null;
            $this->closePeers();
            $this->loop->stop();
        });
    }

    /**
     * Run the shared loop. The facade owns shutdown in its finally block.
     * @return void
     */
    public function run(): void {
        $this->server->run();
    }

    /**
     * Release owned resources after normal stop, external loop stop or failure.
     * Does not cancel unrelated timers or listeners on the shared loop.
     * @return void
     */
    public function release(): void {
        try {
            $this->stopAccepting();
        } finally {
            try {
                if ($this->shutdown_timer !== null) {
                    $this->loop->cancelTimer($this->shutdown_timer);
                    $this->shutdown_timer = null;
                }
                $this->removeSignals();
            } finally {
                $this->closePeers();
            }
        }
    }

    /**
     * Force-close a peer without preventing cleanup of other transports.
     * @param TcpConnection $peer TCP transport.
     * @return void
     */
    private function forceClose(TcpConnection $peer): void {
        unset($this->peers[$peer]);
        try {
            $peer->close();
        } catch (Throwable) {
            OWebsocketLogger::write('error', 'tcp_close_failed', 'TCP transport close failed during shutdown.');
        }
    }

    /**
     * Force-close remaining TCP connections using a stable snapshot.
     * @return void
     */
    private function closePeers(): void {
        foreach (iterator_to_array($this->peers, false) as $peer) {
            $this->forceClose($peer);
        }
    }
}
