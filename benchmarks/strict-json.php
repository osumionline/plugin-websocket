<?php declare(strict_types=1);

use Osumi\OsumiFramework\Plugins\OWebsocketError;
use Osumi\OsumiFramework\Plugins\OWebsocketErrorCorrelation;
use Osumi\OsumiFramework\Plugins\OWebsocketJsonAnalyzer;
use Osumi\OsumiFramework\Plugins\OWebsocketJsonAnalysisError;
use Osumi\OsumiFramework\Plugins\OWebsocketMessageEnvelope;

// Standalone comparison of the dispatcher input stage, not a network benchmark.
foreach (['OWebsocketError', 'OWebsocketJsonType', 'OWebsocketJsonAnalysisError', 'OWebsocketJsonValue',
    'OWebsocketJsonAnalyzer', 'OWebsocketMessageEnvelope', 'OWebsocketErrorCorrelation'] as $class) {
    require_once dirname(__DIR__) . '/src/' . $class . '.php';
}

/**
 * Run the strict input stages and optionally extract a correlation ID from a valid tree.
 * Does not include action lookup, authentication, user callbacks, ORequest or rendering.
 * @param string $message Original input.
 * @param OWebsocketErrorCorrelation|null $correlation Optional error correlation policy.
 * @return array{string,string|null} Input outcome and ID when this stage rejects the input.
 */
function strictInput(string $message, ?OWebsocketErrorCorrelation $correlation): array {
    $root = OWebsocketJsonAnalyzer::analyze($message);
    if ($root instanceof OWebsocketJsonAnalysisError) {
        return [$root === OWebsocketJsonAnalysisError::InvalidJson ? 'invalid_json' : 'bad_request', null];
    }
    $envelope = OWebsocketMessageEnvelope::parse($message, 64);
    if ($envelope instanceof OWebsocketError) {
        return [$envelope->value, $envelope === OWebsocketError::InvalidJson ? null : $correlation?->extractFromValue($root)];
    }
    return ['ok', null];
}

/**
 * Measure each bounded operation with correctness checks and without retaining trees.
 * @param Closure(): array{string,string|null} $operation Input stages to measure.
 * @param array{string,string|null} $expected Expected outcome.
 * @param int $iterations Operations in each of five samples.
 * @return array{samples_us_per_call:list<float>,median_us_per_call:float,max_peak_delta_bytes:int}
 */
function measureStrictInput(Closure $operation, array $expected, int $iterations): array {
    if ($operation() !== $expected) {
        throw new RuntimeException('Unexpected input benchmark warmup result.');
    }
    $samples = [];
    $peak = 0;
    for ($sample = 0; $sample < 5; $sample++) {
        gc_collect_cycles();
        $baseline = memory_get_usage(false);
        memory_reset_peak_usage();
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; $i++) {
            if ($operation() !== $expected) {
                throw new RuntimeException('Unexpected input benchmark result.');
            }
        }
        $samples[] = (hrtime(true) - $start) / $iterations / 1000;
        $peak = max($peak, memory_get_peak_usage(false) - $baseline);
    }
    $sorted = $samples;
    sort($sorted, SORT_NUMERIC);
    return ['samples_us_per_call'=>$samples, 'median_us_per_call'=>$sorted[2], 'max_peak_delta_bytes'=>$peak];
}

$policy = new OWebsocketErrorCorrelation(['data','requestId'], 64);
$wide = '{"action":"read","data":{"requestId":"bench-id","values":[' . str_repeat('0,', 32000) . '0]}}';
$cases = [
    'request' => ['{"action":"read","data":{"requestId":"bench-id","page":1}}', 2000, 'ok', 'ok', null],
    'nested' => ['{"action":"read","data":{"requestId":"bench-id","items":[{"id":"9223372036854775808","quantity":2}],"object":{},"list":[],"enabled":true}}', 1000, 'ok', 'ok', null],
    'wide' => [$wide, 20, 'ok', 'ok', null],
    'duplicate_late' => [substr($wide, 0, -2) . ',"\u0072equestId":"other"}}', 20, 'ok', 'bad_request', null],
    'bad_envelope' => ['{"data":{"requestId":"bench-id"}}', 2000, 'bad_request', 'bad_request', 'bench-id'],
    'malformed_late' => [$wide . '!', 20, 'invalid_json', 'invalid_json', null],
    'oversize' => ['{"action":"read","data":{"large":"' . str_repeat('x', 65536) . '"}}', 20, 'ok', 'bad_request', null],
];
$result = ['php'=>PHP_VERSION,'php_binary'=>PHP_BINARY,'memory_limit'=>ini_get('memory_limit'),
    'opcache_cli'=>ini_get('opcache.enable_cli'),'depth'=>64,'max_bytes'=>OWebsocketJsonAnalyzer::DEFAULT_MAX_BYTES,
    'max_nodes'=>OWebsocketJsonAnalyzer::DEFAULT_MAX_NODES,'samples'=>5,'cases'=>[]];
foreach ($cases as $name => [$message,$iterations,$legacy,$strict,$id]) {
    $result['cases'][$name] = [
        'bytes'=>strlen($message),'iterations_per_sample'=>$iterations,
        'legacy_outcome'=>$legacy,'strict_outcome'=>$strict,'strict_correlated_id'=>$id,
        'legacy'=>measureStrictInput(static function () use ($message): array {
            $envelope = OWebsocketMessageEnvelope::parse($message, 64);
            return [$envelope instanceof OWebsocketError ? $envelope->value : 'ok', null];
        }, [$legacy,null], $iterations),
        'strict'=>measureStrictInput(static fn (): array => strictInput($message, null), [$strict,null], $iterations),
        'strict_with_correlation'=>measureStrictInput(static fn (): array => strictInput($message, $policy), [$strict,$id], $iterations),
    ];
}
echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
