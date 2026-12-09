<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use InvalidArgumentException;
use Ratchet\Http\HttpServer;
use Ratchet\Http\Router;
use Ratchet\Server\IoServer;
use Ratchet\WebSocket\WsServer;
use React\EventLoop\LoopInterface;
use React\Socket\SocketServer;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/** Internal composition of the WebSocket server; the public facade is OWebsocket. */
final class OWebsocketServer {
    private SocketServer $socket;
    private IoServer $server;

    /**
     * Build the HTTP router, WebSocket handler and TCP listener on one event loop.
     * The host is the HTTP routing host, not the bind address.
     *
     * @param string $host HTTP host accepted by the route.
     * @param int $port TCP port; zero requests an ephemeral port.
     * @param string $path WebSocket endpoint path.
     * @param string $bind_address IPv4 or IPv6 address to listen on.
     * @param LoopInterface $loop Event loop shared by all server components.
     * @throws InvalidArgumentException If the port or bind address is invalid.
     * @return void
     */
    public function __construct(string $host, int $port, string $path, string $bind_address, LoopInterface $loop) {
        if ($port < 0 || $port > 65535) {
            throw new InvalidArgumentException('WebSocket port must be between 0 and 65535.');
        }
        if (filter_var($bind_address, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('WebSocket bind_address must be an IPv4 or IPv6 address.');
        }

        $ws = new WsServer(new OWebsocketHandler());
        $routes = new RouteCollection();
        // Preserve the host/path/GET routing of Ratchet App. Origin policy is addressed in hito 4.
        $routes->add('websocket', new Route($path, ['_controller' => $ws], [], [], $host, [], ['GET']));
        $http = new HttpServer(new Router(new UrlMatcher($routes, new RequestContext())));
        $address = str_contains($bind_address, ':') ? '[' . $bind_address . ']' : $bind_address;
        $this->socket = new SocketServer($address . ':' . $port, [], $loop);

        try {
            $this->server = new IoServer($http, $this->socket, $loop);
            // Preserve Ratchet App's protocol keepalive; configurable heartbeat follows in hito 3.
            $ws->enableKeepAlive($loop, 30);
        } catch (\Throwable $e) {
            $this->socket->close();
            throw $e;
        }
    }

    /**
     * Return the actual bound TCP address, including an assigned ephemeral port.
     *
     * @return string|null Listening address, or null if no longer listening.
     */
    public function getAddress(): ?string {
        return $this->socket->getAddress();
    }

    /**
     * Run the shared loop and release the listening socket when it returns.
     * Full connection and timer shutdown is implemented in a later block.
     *
     * @return void
     */
    public function run(): void {
        try {
            $this->server->run();
        } finally {
            $this->socket->close();
        }
    }
}
