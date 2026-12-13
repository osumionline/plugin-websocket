<?php declare(strict_types=1);

use Composer\InstalledVersions;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\OWebsocketChannelContext;
use Osumi\OsumiFramework\Plugins\OWebsocketChannelOperation;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\LoginComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Ofw\CounterComponent;
use Osumi\OsumiFramework\Web\ORequest;
use React\EventLoop\Loop;

require dirname(__DIR__) . '/vendor/autoload.php';

/** Synthetic benchmark action; never register it in an application. */
final class BenchmarkChannelComponent {
    public static string $profile = 'legacy';

    /**
     * Join the synthetic room, inspect aggregate state or send a numbered notification.
     * @param ORequest $request Request from an authenticated benchmark peer.
     * @return string JSON acknowledgment.
     */
    public function render(ORequest $request): string {
        if ($request->getParamString('operation') === 'join') {
            return json_encode(['status' => OWebsocket::joinAuthorizedChannel('bench:room') ? 'ok' : 'error'], JSON_THROW_ON_ERROR);
        }
        if ($request->getParamString('operation') === 'diagnostics') {
            $snapshot = [
                'diagnostics' => OWebsocket::getDiagnostics(),
                'php_used_bytes' => memory_get_usage(false),
                'php_allocated_bytes' => memory_get_usage(true),
                'gc_status' => gc_status(),
                'gc_enabled' => gc_enabled(),
            ];
            // Explicit diagnostic experiment only; never collect on a production timer.
            if ($request->getParam('collect_gc') === true) {
                $snapshot['gc_collected_cycles'] = gc_collect_cycles();
                $snapshot['php_used_after_gc_bytes'] = memory_get_usage(false);
                $snapshot['php_allocated_after_gc_bytes'] = memory_get_usage(true);
                $snapshot['gc_status_after'] = gc_status();
            }
            return json_encode($snapshot, JSON_THROW_ON_ERROR);
        }
        $sequence = $request->getParamInt('sequence', 0);
        $json = json_encode(['event' => 'benchmark', 'sequence' => $sequence], JSON_THROW_ON_ERROR);
        if (in_array(self::$profile, ['detailed', 'combined'], true)) {
            $context = self::$profile === 'combined'
                ? new OWebsocketChannelContext(['kind' => 'benchmark', 'sequence' => $sequence]) : null;
            $result = OWebsocket::sendToChannelDetailed('bench:room', $json, $context);
            if ($result->aborted || $result->candidates !== $result->accepted
                || $result->authorized !== $result->accepted || $result->authorizationAttemptFailures !== 0
                || $result->denied !== 0 || $result->skipped !== 0 || $result->unprocessed !== 0
                || $result->authenticationFailures !== 0 || $result->authorizationFailures !== 0
                || $result->transportFailures !== 0) {
                throw new RuntimeException('Unexpected detailed delivery outcome.');
            }
            $count = $result->accepted;
        } else {
            $count = OWebsocket::sendToChannel('bench:room', $json);
        }
        return json_encode(['status' => 'ok', 'delivered' => $count], JSON_THROW_ON_ERROR);
    }
}

try {
    if (PHP_OS_FAMILY !== 'Linux' || !function_exists('pcntl_signal') || !isset($argv[1], $argv[2], $argv[3]) || !is_dir($argv[1])) {
        throw new RuntimeException('Use the Linux benchmark runner with CLI pcntl enabled.');
    }
    $root = rtrim($argv[1], '/') . '/';
    $capacity = (int) $argv[2];
    $probe_ms = (int) $argv[3];
    $profile = $argv[4] ?? 'legacy';
    if (!in_array($profile, ['legacy', 'correlation', 'strict', 'detailed', 'combined'], true)) {
        throw new InvalidArgumentException('Invalid extension profile.');
    }
    BenchmarkChannelComponent::$profile = $profile;
    if ($capacity < 1 || $capacity > 500 || $probe_ms < 0 || $probe_ms > 1000) {
        throw new InvalidArgumentException('Invalid benchmark settings.');
    }
    $config = new OConfig($root);
    $config->setLog('name', 'websocket-benchmark');
    $settings = [
        'host' => 'localhost', 'bind_address' => '127.0.0.1', 'port' => 0, 'path' => '/benchmark',
        'debug' => true, 'handle_signals' => true,
        'allowed_origins' => ['https://benchmark.example.test'], 'allow_missing_origin' => false,
        'max_tcp_connections' => $capacity + 8, 'max_connections' => $capacity + 8,
        'max_unauthenticated_connections' => 32, 'handshake_timeout' => 10, 'authentication_timeout' => 30,
        'heartbeat_interval' => 30, 'heartbeat_timeout' => 60, 'max_message_bytes' => 65536,
        'max_messages_per_second' => 0, 'max_frames_per_second' => 0, 'max_frames_per_message' => 128, 'max_json_depth' => 64,
    ];
    $config->setPluginConfig('websocket', $settings);
    $GLOBALS['core'] = (object) ['config' => $config];
    $errors = 0;
    OWebsocket::setLogger(static function (string $level, string $event, string $message) use (&$errors): void {
        if ($event === 'server_listening') {
            fwrite(STDOUT, "BENCH_READY $message\n");
            fflush(STDOUT);
        } elseif ($level === 'error') {
            $errors++;
            fwrite(STDERR, "BENCH_ERROR $event\n");
        }
    });
    OWebsocketAction::register('login', LoginComponent::class);
    OWebsocketAction::register('counter', CounterComponent::class);
    OWebsocketAction::register('private-counter', CounterComponent::class, true);
    OWebsocketAction::register('channel', BenchmarkChannelComponent::class, true);
    OWebsocket::setValidateMethod(static function (string $token) use ($capacity): ?array {
        if (preg_match('/\Abench-([1-9][0-9]{0,2})\z/', $token, $matches) !== 1 || (int) $matches[1] > $capacity) {
            return null;
        }
        return ['id' => (int) $matches[1]];
    });
    OWebsocket::setChannelAuthorizer(static fn (string $channel, int|string $id, array $claims): bool => $channel === 'bench:room');
    if (in_array($profile, ['correlation', 'combined'], true)) {
        OWebsocket::setErrorCorrelation(['data', 'requestId']);
    }
    if (in_array($profile, ['strict', 'combined'], true)) {
        OWebsocket::setStrictJson(true);
    }
    if ($profile === 'combined') {
        OWebsocket::setContextualChannelAuthorizer(static function (
            string $channel, int|string $id, array $claims, OWebsocketChannelOperation $operation,
            ?OWebsocketChannelContext $context
        ): bool {
            return $channel === 'bench:room' && ($operation === OWebsocketChannelOperation::Join
                || ($context?->get('kind') === 'benchmark' && is_int($context->get('sequence'))));
        });
    }
    $loop = Loop::get();
    $lags = [];
    if ($probe_ms > 0) {
        $period = $probe_ms / 1000;
        $previous = null;
        OWebsocket::addPeriodicTimer($period, static function () use (&$previous, &$lags, $period): void {
            $now = hrtime(true);
            // Inter-tick excess, not cumulative drift against a wall clock.
            if ($previous !== null && count($lags) < 100000) {
                $lags[] = max(0.0, ($now - $previous) / 1e6 - $period * 1000);
            }
            $previous = $now;
        });
    }
    // Safety watchdog, outside plugin timer registry; no repeated polling.
    $watchdog = $loop->addTimer(600, static function (): void { OWebsocket::stop(); });
    try {
        OWebsocket::start();
    } finally {
        $loop->cancelTimer($watchdog);
    }
    $versions = [];
    foreach (['cboden/ratchet', 'ratchet/rfc6455', 'react/event-loop', 'react/socket', 'osumionline/framework'] as $name) {
        $versions[$name] = InstalledVersions::getPrettyVersion($name);
    }
    $report = [
        'php' => PHP_VERSION, 'php_binary' => PHP_BINARY, 'loop' => get_class($loop),
        'memory_limit' => ini_get('memory_limit'), 'opcache_cli' => ini_get('opcache.enable_cli'),
        'packages' => $versions, 'settings' => $settings, 'probe_ms' => $probe_ms,
        'extension_profile' => $profile,
        'facade_sha256' => hash_file('sha256', dirname(__DIR__) . '/src/OWebsocket.php'),
        'server_sha256' => hash_file('sha256', __FILE__),
        'loop_lag_ms' => $lags, 'plugin_errors' => $errors, 'diagnostics_after_stop' => OWebsocket::getDiagnostics(),
        'php_peak_allocated_bytes' => memory_get_peak_usage(true),
    ];
    if (file_put_contents($root . 'server-report.json', json_encode($report, JSON_THROW_ON_ERROR)) === false) {
        throw new RuntimeException('Cannot write benchmark report.');
    }
    // The loop should return naturally after all plugin and watchdog work is removed.
    $loop->run();
} catch (Throwable $e) {
    fwrite(STDERR, 'BENCH_FAILURE ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
