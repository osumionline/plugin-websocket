<?php declare(strict_types=1);

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\ConnectionCountComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\DispatchHandler;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\LoginComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Ofw\CounterComponent;
use Ratchet\Http\HttpServer;
use Ratchet\Server\IoServer;
use Ratchet\WebSocket\WsServer;
use React\EventLoop\Factory;
use React\Socket\SocketServer;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

// Standalone child-process fixture. No application services or database.
try {
    $mode = $argv[1] ?? '';
    $root = $argv[2] ?? '';
    if (!in_array($mode, ['dispatch', 'legacy'], true) || !is_dir($root)) {
        throw new RuntimeException('Invalid fixture arguments.');
    }
    $root = rtrim($root, '/\\') . '/';
    $port = (int) ($argv[3] ?? 0);
    $config = new OConfig($root);
    $config->setLog('name', 'websocket-network-fixture');
    $config->setPluginConfig('websocket', [
        'host' => 'localhost', 'port' => $port, 'path' => '/fixture', 'debug' => false,
    ]);
    $GLOBALS['core'] = (object) ['config' => $config];
    OWebsocketAction::register('counter', CounterComponent::class);
    OWebsocketAction::register('private-counter', CounterComponent::class, true);
    OWebsocketAction::register('login', LoginComponent::class);
    OWebsocketAction::register('connection-count', ConnectionCountComponent::class);
    OWebsocket::setValidateMethod(static fn (string $token): ?array => match ($token) {
        'fixture-a' => ['id' => 7],
        'fixture-b' => ['id' => 8],
        default => null,
    });

    if ($mode === 'legacy') {
        // Actual production start(); it does not expose a readiness callback.
        fwrite(STDOUT, "STARTING $port\n");
        fflush(STDOUT);
        OWebsocket::start();
        exit(0);
    }

    // Real Ratchet/ReactPHP stack, with a test-only dispatcher adapter.
    $loop = Factory::create();
    $socket = new SocketServer('127.0.0.1:0', [], $loop);
    $server = new IoServer(new HttpServer(new WsServer(new DispatchHandler())), $socket, $loop);
    $boundPort = parse_url((string) $socket->getAddress(), PHP_URL_PORT);
    if (!is_int($boundPort) || $boundPort < 1) {
        throw new RuntimeException('No local port assigned.');
    }
    // Watchdog ensures the fixture cannot remain alive indefinitely.
    $loop->addTimer(15, static function () use ($socket, $loop): void {
        $socket->close();
        $loop->stop();
    });
    fwrite(STDOUT, "READY $boundPort\n");
    fflush(STDOUT);
    $server->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'FIXTURE_EXCEPTION ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL);
    exit(23);
}
