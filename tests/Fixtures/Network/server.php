<?php declare(strict_types=1);

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleEvent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\LifecycleProbeComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\ConnectionCountComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\LoginComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\TimerProbeComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Ofw\CounterComponent;
require dirname(__DIR__, 3) . '/vendor/autoload.php';

// Standalone child-process fixture. No application services or database.
try {
    $root = $argv[1] ?? '';
    if (!is_dir($root)) {
        throw new RuntimeException('Invalid fixture arguments.');
    }
    $root = rtrim($root, '/\\') . '/';
    $config = new OConfig($root);
    $config->setLog('name', 'websocket-network-fixture');
    $config->setPluginConfig('websocket', [
        'host' => 'localhost', 'bind_address' => '127.0.0.1', 'port' => 0, 'path' => '/fixture', 'debug' => true,
    ]);
    $GLOBALS['core'] = (object) ['config' => $config];
    OWebsocketAction::register('counter', CounterComponent::class);
    OWebsocketAction::register('private-counter', CounterComponent::class, true);
    OWebsocketAction::register('login', LoginComponent::class);
    OWebsocketAction::register('connection-count', ConnectionCountComponent::class);
    OWebsocketAction::register('timer-probe', TimerProbeComponent::class, true);
    OWebsocketAction::register('lifecycle-probe', LifecycleProbeComponent::class, true);
    foreach (OWebsocketLifecycleEvent::cases() as $event) {
        OWebsocket::on($event, LifecycleProbeComponent::observe(...));
    }
    OWebsocket::addTimer(0.001, static function (): void {
        TimerProbeComponent::$startup_runs++;
    });
    OWebsocket::setValidateMethod(static fn (string $token): ?array => match ($token) {
        'fixture-a' => ['id' => 7],
        'fixture-b' => ['id' => 8],
        default => null,
    });

    // Actual public server; a bounded fixture watchdog runs on the same ReactPHP loop.
    $loop = \React\EventLoop\Loop::get();
    $loop->addTimer(15, static function () use ($loop): void {
        $loop->stop();
    });
    OWebsocket::start();
    if (TimerProbeComponent::$stop_timer_id !== null) {
        if (OWebsocket::hasTimer(TimerProbeComponent::$stop_timer_id)) {
            throw new RuntimeException('Application timer leaked after start() returned.');
        }
        fwrite(STDOUT, "FIXTURE_TIMERS_CLEARED\n");
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'FIXTURE_EXCEPTION ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL);
    exit(23);
}
