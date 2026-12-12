<?php declare(strict_types=1);

use Osumi\OsumiFramework\Plugins\OWebsocketJsonAnalyzer;
use Osumi\OsumiFramework\Plugins\OWebsocketJsonAnalysisError;
use Osumi\OsumiFramework\Plugins\OWebsocketJsonValue;

// Standalone CLI microbenchmark; no framework, sockets, vendor or external data.
foreach (['OWebsocketJsonType', 'OWebsocketJsonAnalysisError', 'OWebsocketJsonValue', 'OWebsocketJsonAnalyzer'] as $class) {
    require_once dirname(__DIR__) . '/src/' . $class . '.php';
}

/**
 * Measure repeated calls and check their outcomes without retaining the result trees.
 * Peak delta describes PHP used memory above the start of each sample, not RSS.
 *
 * @param Closure(): bool $operation Measured operation with correctness check.
 * @param int $iterations Operations in each sample.
 * @return array{samples_us_per_call:list<float>,median_us_per_call:float,max_peak_delta_bytes:int}
 */
function measureAnalysis(Closure $operation, int $iterations): array {
    if (!$operation()) {
        throw new RuntimeException('JSON benchmark warmup returned an unexpected outcome.');
    }
    $samples = [];
    $peak = 0;
    for ($sample = 0; $sample < 5; $sample++) {
        gc_collect_cycles();
        $baseline = memory_get_usage(false);
        memory_reset_peak_usage();
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; $i++) {
            if (!$operation()) {
                throw new RuntimeException('JSON benchmark returned an unexpected outcome.');
            }
        }
        $elapsed = hrtime(true) - $start;
        $peak = max($peak, memory_get_peak_usage(false) - $baseline);
        $samples[] = $elapsed / $iterations / 1000;
    }
    $sorted = $samples;
    sort($sorted, SORT_NUMERIC);
    return ['samples_us_per_call' => $samples, 'median_us_per_call' => $sorted[2], 'max_peak_delta_bytes' => $peak];
}

$wide = '[' . str_repeat('0,', 32766) . '0]';
$lateDuplicate = '{"name":0,"values":[' . str_repeat('0,', 16000) . '0],"\\u006eame":1}';
$wideRequestPrefix = '{"action":"missing","data":{"requestId":"bench-id","values":[';
$wideRequest = $wideRequestPrefix . str_repeat('0,', 32000) . '0]}}';
$escaped = '"' . str_repeat('\\u0061', 10922) . '"';
$cases = [
    'request' => ['{"action":"example.read","data":{"requestId":"a129ff10","page":1}}', 2000, true, null],
    'nested' => ['{"action":"example.update","data":{"items":[{"id":"9223372036854775808","quantity":2,"enabled":true}],"options":{},"tags":[],"value":null,"number":1e9999}}', 1000, true, null],
    'depth_boundary' => [str_repeat('[', 63) . '0' . str_repeat(']', 63), 200, true, null],
    'wide_boundary' => [$wide, 20, true, null],
    'wide_request' => [$wideRequest, 20, true, null],
    'escaped_boundary' => [$escaped, 20, true, null],
    'duplicate_late' => [$lateDuplicate, 20, true, OWebsocketJsonAnalysisError::DuplicateProperty],
    'malformed_late' => [$wide . '!', 20, false, OWebsocketJsonAnalysisError::InvalidJson],
    'oversize' => [$escaped . '   ', 20, true, OWebsocketJsonAnalysisError::LimitExceeded],
];
$result = [
    'php' => PHP_VERSION,
    'php_binary' => PHP_BINARY,
    'os' => PHP_OS_FAMILY,
    'php_int_size' => PHP_INT_SIZE,
    'memory_limit' => ini_get('memory_limit'),
    'opcache_cli' => ini_get('opcache.enable_cli'),
    'depth' => 64,
    'max_bytes' => OWebsocketJsonAnalyzer::DEFAULT_MAX_BYTES,
    'max_nodes' => OWebsocketJsonAnalyzer::DEFAULT_MAX_NODES,
    'samples' => 5,
    'cases' => [],
];
foreach ($cases as $name => [$message, $iterations, $native_valid, $expected_error]) {
    $expected_id = match ($name) {
        'request' => 'a129ff10',
        'wide_request' => 'bench-id',
        default => $expected_error,
    };
    $result['cases'][$name] = [
        'bytes' => strlen($message),
        'iterations_per_sample' => $iterations,
        'native_valid' => $native_valid,
        'analysis_outcome' => $expected_error?->value ?? 'value',
        'extraction_outcome' => $expected_id instanceof OWebsocketJsonAnalysisError ? $expected_id->value : ($expected_id === null ? 'missing' : 'string'),
        'string_extraction' => measureAnalysis(static fn (): bool => OWebsocketJsonAnalyzer::extractString($message, ['data', 'requestId']) === $expected_id, $iterations),
        'native_validation' => measureAnalysis(static fn (): bool => json_validate($message, 64) === $native_valid, $iterations),
        'typed_analysis' => measureAnalysis(static function () use ($message, $expected_error): bool {
            $value = OWebsocketJsonAnalyzer::analyze($message);
            return $expected_error === null ? $value instanceof OWebsocketJsonValue : $value === $expected_error;
        }, $iterations),
    ];
}
echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
