<?php declare(strict_types=1);

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleEvent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\LifecycleProbeComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\ConnectionCountComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\ChannelProbeComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\ExternalScenario;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\LoginComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\TimerProbeComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\SessionProbeComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\RevocationProbeComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\OutboundProbeComponent;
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
        'allowed_origins' => ['https://void.example.test:8443', 'https://admin.example.test'],
        'allow_missing_origin' => false,
    ]);
    $GLOBALS['core'] = (object) ['config' => $config];
    OWebsocketAction::register('counter', CounterComponent::class);
    OWebsocketAction::register('private-counter', CounterComponent::class, true);
    OWebsocketAction::register('login', LoginComponent::class);
    OWebsocketAction::register('connection-count', ConnectionCountComponent::class);
    OWebsocketAction::register('channel-probe', ChannelProbeComponent::class, true);
    OWebsocketAction::register('timer-probe', TimerProbeComponent::class, true);
    OWebsocketAction::register('session-probe', SessionProbeComponent::class, true);
    OWebsocketAction::register('revocation-probe', RevocationProbeComponent::class, true);
    OWebsocketAction::register('outbound-probe', OutboundProbeComponent::class, true);
    OWebsocketAction::register('lifecycle-probe', LifecycleProbeComponent::class, true);
    foreach (OWebsocketLifecycleEvent::cases() as $event) {
        OWebsocket::on($event, LifecycleProbeComponent::observe(...));
    }
    OWebsocket::addTimer(0.001, static function (): void {
        TimerProbeComponent::$startup_runs++;
    });
    OWebsocket::setValidateMethod(static fn (string $token): ?array => match ($token) {
        'fixture-a' => OutboundProbeComponent::$expired ? null : ['id' => 7, 'session' => 'first'],
        'fixture-a2' => ['id' => 7, 'session' => 'second'],
        'fixture-b' => ['id' => 8],
        'fixture-throws' => throw new RuntimeException('fixture-validator-private-error'),
        default => null,
    });

    OWebsocket::setChannelAuthorizer(static fn (string $channel, int|string $id, array $claims): bool =>
        in_array($channel, ['room:12', 'room:25'], true) && ($id === 7 || ($id === 8 && !ChannelProbeComponent::$denyAdmin)));

    // Actual public server; each run has a bounded, external fixture watchdog.
    $loop = \React\EventLoop\Loop::get();
    $mode = $argv[2] ?? 'single';
    if ($mode === 'contextual-channel') {
        OWebsocket::setContextualChannelAuthorizer(static function (
            string $channel, int|string $id, array $claims,
            \Osumi\OsumiFramework\Plugins\OWebsocketChannelOperation $operation,
            ?\Osumi\OsumiFramework\Plugins\OWebsocketChannelContext $context
        ): bool {
            if (OWebsocket::getCurrentConnectionId() !== null || isset($claims['token'])) {
                throw new RuntimeException('Unexpected policy context.');
            }
            if ($operation === \Osumi\OsumiFramework\Plugins\OWebsocketChannelOperation::Join) {
                return $context === null && in_array($channel, ['room:12', 'room:25'], true);
            }
            return $channel === 'room:25' && $context?->get('recipient') === $id;
        });
    }
    if ($mode === 'error-correlation') {
        OWebsocket::setErrorCorrelation(['data', 'requestId'], 36);
        OWebsocketAction::register('invalid-response', \Osumi\OsumiFramework\Plugins\Tests\Fixtures\InvalidResponseComponent::class);
        OWebsocketAction::register('broken', \Osumi\OsumiFramework\Plugins\Tests\Fixtures\Ofw\BrokenComponent::class);
    }
    if ($mode === 'strict-json') {
        OWebsocket::setErrorCorrelation(['data', 'requestId'], 36);
        OWebsocket::setStrictJson(true, static function (string $action, \Osumi\OsumiFramework\Plugins\OWebsocketJsonValue $root): bool {
            return array_diff($root->getPropertyNames() ?? [], ['action', 'data']) === [];
        });
        OWebsocketAction::register('original-json', \Osumi\OsumiFramework\Plugins\Tests\Fixtures\OriginalJsonComponent::class);
    }
    $external_scenario_id = $mode === 'external-scenario' ? ExternalScenario::register($root) : null;
    if ($mode === 'external-events') {
        // A simulated independent source, registered before the server starts.
        // Wait for the synthetic recipients to be ready, without a push action.
        $source_id = 0;
        $source_id = OWebsocket::addEventSource(0.02, static function (int $limit): array {
            if (OWebsocket::getCurrentConnectionId() !== null) {
                throw new RuntimeException('Unexpected poll context.');
            }
            return count(OWebsocket::getChannelConnections('room:12')) === 2
                ? ['room', 'user'] : [];
        }, static function (mixed $event) use (&$source_id): void {
            if (OWebsocket::getCurrentConnectionId() !== null) {
                throw new RuntimeException('Unexpected handler context.');
            }
            if ($event === 'room') {
                OWebsocket::sendToChannel('room:12', '{"event":"external-room"}');
            } else {
                OWebsocket::sendToUser(7, '{"event":"external-user"}');
                OWebsocket::cancelTimer($source_id);
                OWebsocket::broadcast('{"event":"external-marker"}');
            }
        }, 2);
    }
    if (in_array($mode, ['origin-default', 'origin-missing', 'origin-wildcard'], true)) {
        $settings = $config->getPluginConfig('websocket');
        if ($mode === 'origin-default') {
            unset($settings['allowed_origins'], $settings['allow_missing_origin']);
        } elseif ($mode === 'origin-missing') {
            $settings['allow_missing_origin'] = true;
        } else {
            $settings['allowed_origins'] = ['*'];
        }
        $config->setPluginConfig('websocket', $settings);
    }
    if (in_array($mode, ['limit-tcp', 'limit-upgrade', 'limit-authentication'], true)) {
        $settings = $config->getPluginConfig('websocket');
        if ($mode === 'limit-tcp') {
            $settings['max_tcp_connections'] = 1;
            $settings['handshake_timeout'] = 0.8;
        } elseif ($mode === 'limit-upgrade') {
            $settings['max_connections'] = 2;
            $settings['max_unauthenticated_connections'] = 1;
            $settings['authentication_timeout'] = 0;
        } else {
            $settings['authentication_timeout'] = 1.2;
        }
        $config->setPluginConfig('websocket', $settings);
    }
    if (in_array($mode, ['inbound-size', 'inbound-rate', 'inbound-frame-rate', 'inbound-fragments'], true)) {
        $settings = $config->getPluginConfig('websocket');
        $settings['max_messages_per_second'] = 0;
        $settings['max_frames_per_second'] = 0;
        if ($mode === 'inbound-size') {
            $settings['max_message_bytes'] = 256;
        } elseif ($mode === 'inbound-rate') {
            $settings['max_messages_per_second'] = 3;
        } elseif ($mode === 'inbound-frame-rate') {
            $settings['max_frames_per_second'] = 3;
        } else {
            $settings['max_frames_per_message'] = 3;
        }
        $config->setPluginConfig('websocket', $settings);
    }
    if ($mode === 'json-depth') {
        $settings = $config->getPluginConfig('websocket');
        $settings['max_json_depth'] = 4;
        $config->setPluginConfig('websocket', $settings);
    }
    if ($mode === 'heartbeat') {
        $settings = $config->getPluginConfig('websocket');
        $settings['heartbeat_interval'] = 0.5;
        $settings['heartbeat_timeout'] = 0.9;
        $config->setPluginConfig('websocket', $settings);
    }
    if ($mode === 'failed-start') {
        $blocker = null;
        try {
            $settings = $config->getPluginConfig('websocket');
            // Avoid Windows-specific port reuse semantics in this fixture.
            if (PHP_OS_FAMILY === 'Windows') {
                $settings['port'] = -1;
            } else {
                $blocker = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
                if (!is_resource($blocker)) {
                    throw new RuntimeException('Cannot create bind-failure fixture.');
                }
                $settings['port'] = (int) substr(strrchr(stream_socket_get_name($blocker, false), ':'), 1);
            }
            $config->setPluginConfig('websocket', $settings);
            $pending = OWebsocket::addPeriodicTimer(60, static function (): void {});
            $failed = false;
            $guard = $loop->addTimer(1.0, static function () use ($loop): void { $loop->stop(); });
            try {
                OWebsocket::start();
            } catch (RuntimeException | InvalidArgumentException) {
                $failed = true;
            } finally {
                $loop->cancelTimer($guard);
            }
            if (!$failed || OWebsocket::isRunning() || OWebsocket::hasTimer($pending)) {
                throw new RuntimeException('Failed start left a running server or timer.');
            }
            $settings['port'] = 0;
            $config->setPluginConfig('websocket', $settings);
            fwrite(STDOUT, "FIXTURE_START_FAILURE_CLEARED\n");
        } finally {
            if (is_resource($blocker)) {
                fclose($blocker);
            }
        }
    }
    $runs = $mode === 'restart' ? 2 : 1;
    for ($run = 1; $run <= $runs; $run++) {
        $watchdog = $loop->addTimer(15, static function () use ($loop): void {
            $loop->stop();
        });
        try {
            OWebsocket::start();
        } finally {
            $loop->cancelTimer($watchdog);
        }
        if (TimerProbeComponent::$stop_timer_id !== null) {
            if (OWebsocket::hasTimer(TimerProbeComponent::$stop_timer_id)) {
                throw new RuntimeException('Application timer leaked after start() returned.');
            }
            fwrite(STDOUT, "FIXTURE_TIMERS_CLEARED\n");
        }
        if ($external_scenario_id !== null) {
            if (OWebsocket::hasTimer($external_scenario_id) || OWebsocket::getDiagnostics()['timers'] !== 0) {
                throw new RuntimeException('External scenario source leaked after shutdown.');
            }
            fwrite(STDOUT, "FIXTURE_EXTERNAL_SOURCE_CLEARED\n");
        }
        $state = json_decode(OWebsocket::getDebugInfo(), true, 512, JSON_THROW_ON_ERROR);
        if (OWebsocket::isRunning() || OWebsocket::stop() || OWebsocket::getCurrentConnectionId() !== null ||
            $state['connections'] !== [] || $state['users'] !== [] ||
            OWebsocket::getDiagnostics()['channels'] !== 0 || OWebsocket::getDiagnostics()['channel_memberships'] !== 0) {
            throw new RuntimeException('Server state leaked after start() returned.');
        }
        fwrite(STDOUT, "FIXTURE_STATE_CLEARED $run\n");
        $shutdownEvents = array_values(array_filter(LifecycleProbeComponent::$events,
            static fn (array $event): bool => $event['reason'] === 'server_stop'));
        fwrite(STDOUT, 'FIXTURE_SHUTDOWN_EVENTS ' . json_encode($shutdownEvents, JSON_THROW_ON_ERROR) . "\n");
        // No watchdog or other external work remains. The loop must return
        // naturally: a leaked keepalive, TCP peer or signal listener prevents it.
        $loop->run();
        fwrite(STDOUT, "FIXTURE_LOOP_EMPTY $run\n");
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'FIXTURE_EXCEPTION ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL);
    exit(23);
}
