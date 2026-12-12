<?php declare(strict_types=1);

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketDeliveryResult;
use Ratchet\ConnectionInterface;

// Standalone synthetic benchmark; no network, SQL, event loop or real credentials.
// An optional checkout root with its own installed dependencies supports baselines.
$root = realpath($argv[1] ?? dirname(__DIR__));
if ($root === false || !is_file($root . '/vendor/autoload.php') || count($argv) > 2) {
    fwrite(STDERR, "Usage: php benchmarks/channel-delivery.php [installed-plugin-root]\n");
    exit(2);
}
require $root . '/vendor/autoload.php';

/** A bounded counting transport: never stores a payload or simulates receipt. */
final class BenchmarkDeliveryConnection implements ConnectionInterface {
    public int $sends = 0;

    /**
     * @param int $resourceId Synthetic process-local ID.
     */
    public function __construct(public int $resourceId) {}

    /**
     * Count a transport invocation without retaining data.
     * @param mixed $data Payload passed by the plugin.
     * @return ConnectionInterface This counting connection.
     */
    public function send($data): ConnectionInterface {
        $this->sends++;
        return $this;
    }

    /**
     * No physical transport is owned by this fixture.
     * @return void
     */
    public function close(): void {}
}

/**
 * Exercise the same protected union with both APIs and verify each return.
 * @param list<string> $channels Selected synthetic channels.
 * @param bool $detailed Whether to request aggregate counters.
 * @param int $expected Number of eligible sockets.
 * @param int $iterations Number of identical batches.
 * @return array{us_per_batch:float,peak_delta_bytes:int} Timing and PHP allocation.
 */
function measureDelivery(array $channels, bool $detailed, int $expected, int $iterations): array {
    $before = memory_get_usage(false);
    memory_reset_peak_usage();
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; $i++) {
        if ($detailed) {
            $result = OWebsocket::sendToChannelsDetailed($channels, '{"event":"benchmark"}');
            if (!$result instanceof OWebsocketDeliveryResult || $result->accepted !== $expected
                || $result->candidates !== $expected || $result->authorized !== $expected || $result->aborted
                || $result->denied || $result->skipped || $result->authenticationFailures
                || $result->authorizationFailures || $result->transportFailures || $result->unprocessed
                || $result->authorizationAttemptFailures) {
                throw new RuntimeException('Unexpected detailed benchmark result.');
            }
            unset($result);
        } elseif (OWebsocket::sendToChannels($channels, '{"event":"benchmark"}') !== $expected) {
            throw new RuntimeException('Unexpected legacy benchmark count.');
        }
    }
    return ['us_per_batch' => (hrtime(true) - $start) / ($iterations * 1000),
        'peak_delta_bytes' => max(0, memory_get_peak_usage(false) - $before)];
}

/**
 * Summarize an odd number of paired samples without discarding any sample.
 * @param list<array{us_per_batch:float,peak_delta_bytes:int}> $samples Observations.
 * @return array<string,mixed> Samples, median and maximum incremental PHP peak.
 */
function summarizeDelivery(array $samples): array {
    $times = array_column($samples, 'us_per_batch');
    $sorted = $times;
    sort($sorted, SORT_NUMERIC);
    return ['samples_us_per_batch' => $times, 'median_us_per_batch' => $sorted[intdiv(count($sorted), 2)],
        'max_peak_delta_bytes' => max(array_column($samples, 'peak_delta_bytes'))];
}

$errors = 0;
OWebsocket::setLogger(static function (string $level) use (&$errors): void {
    if ($level === 'error') {
        $errors++;
    }
});
OWebsocket::setValidateMethod(static fn (string $token): array => ['id' => (int) $token, 'role' => 'reader']);
$has_detailed = method_exists(OWebsocket::class, 'sendToChannelsDetailed');
$report = ['php' => PHP_VERSION, 'php_binary' => PHP_BINARY, 'memory_limit' => ini_get('memory_limit'),
    'opcache_cli' => ini_get('opcache.enable_cli'), 'samples' => 5, 'has_detailed_api' => $has_detailed,
    'facade_sha256' => hash_file('sha256', $root . '/src/OWebsocket.php'),
    'fixture' => 'counting transport; all selected sockets authorized; no network or SQL', 'cases' => []];
if (class_exists(\Composer\InstalledVersions::class)) {
    foreach (['osumionline/framework', 'cboden/ratchet', 'ratchet/rfc6455'] as $package) {
        $report['dependencies'][$package] = \Composer\InstalledVersions::getPrettyVersion($package);
    }
}
foreach ([10 => 1000, 100 => 100, 500 => 40] as $size => $iterations) {
    $sockets = [];
    for ($id = 1; $id <= $size; $id++) {
        $socket = new BenchmarkDeliveryConnection($id);
        $sockets[] = $socket;
        OWebsocket::addConnection($socket);
        OWebsocket::setCurrentConnectionId($id);
        OWebsocket::setUserData($id, (string) $id);
        if (!OWebsocket::joinChannel('bench:a') || !OWebsocket::joinChannel('bench:b')) {
            throw new RuntimeException('Cannot initialize benchmark membership.');
        }
    }
    OWebsocket::setCurrentConnectionId(null);
    foreach (['single' => ['bench:a'], 'overlap' => ['bench:a', 'bench:b', 'bench:a']] as $profile => $channels) {
        // In overlap, the first channel denies and the second allows: one send per socket.
        OWebsocket::setChannelAuthorizer(static fn (string $channel): bool => $profile === 'single' || $channel === 'bench:b');
        $modes = $has_detailed ? ['legacy', 'detailed'] : ['legacy'];
        $samples = array_fill_keys($modes, []);
        $warmup = 10;
        foreach ($sockets as $socket) {
            $socket->sends = 0;
        }
        foreach ($modes as $mode) {
            measureDelivery($channels, $mode === 'detailed', $size, $warmup);
        }
        for ($sample = 0; $sample < 5; $sample++) {
            foreach ($sample % 2 === 0 ? $modes : array_reverse($modes) as $mode) {
                $samples[$mode][] = measureDelivery($channels, $mode === 'detailed', $size, $iterations);
            }
        }
        foreach ($sockets as $socket) {
            if ($socket->sends !== count($modes) * ($warmup + 5 * $iterations)) {
                throw new RuntimeException('Unexpected per-socket send count.');
            }
        }
        $case = ['connections' => $size, 'profile' => $profile, 'iterations_per_sample' => $iterations,
            'legacy' => summarizeDelivery($samples['legacy'])];
        if ($has_detailed) {
            $case['detailed'] = summarizeDelivery($samples['detailed']);
        }
        $report['cases'][$size . '-' . $profile] = $case;
    }
    foreach ($sockets as $socket) {
        OWebsocket::revokeConnection($socket->resourceId);
    }
    unset($sockets, $socket);
    $diag = OWebsocket::getDiagnostics();
    foreach (['connections', 'associated_connections', 'users', 'channels', 'channel_memberships', 'timers'] as $key) {
        if ($diag[$key] !== 0) {
            throw new RuntimeException('Benchmark left registered state.');
        }
    }
}
if ($errors !== 0) {
    throw new RuntimeException('Benchmark reported plugin errors.');
}
$report['plugin_errors'] = $errors;
$report['diagnostics_after_cleanup'] = OWebsocket::getDiagnostics();
echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
