#!/usr/bin/env python3
"""Validate and summarize the raw reports from compare-network.sh."""
import hashlib
import json
import math
import statistics
import sys
from pathlib import Path

VARIANTS = ('baseline-legacy', 'candidate-legacy', 'candidate-combined')
PHASES = ('counter', 'private-counter', 'dispatcher-error')
CLEAN_KEYS = ('connections', 'associated_connections', 'users', 'timers', 'tcp_connections',
              'upgraded_connections', 'awaiting_first_validation', 'channels', 'channel_memberships')


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def number(value):
    return type(value) in (float, int) and math.isfinite(value) and value >= 0


def validate_stats(values, count=None):
    require(type(values['samples']) is int and values['samples'] > 0, 'Missing latency samples')
    if count is not None:
        require(values['samples'] == count, 'Unexpected sample count')
    points = [values[key] for key in ('p50', 'p95', 'p99', 'max')]
    require(all(number(v) for v in points) and points == sorted(points), 'Invalid latency percentiles')


def report_metrics(report, n, cap=2000, recheck=False):
    server = report['server']
    metrics = {
        'idle_cpu_percent_one_core': report['idle_empty']['cpu_percent_one_core'],
        'idle_rss_bytes': report['resources_empty']['rss_bytes'],
        'recovered_rss_bytes': report['resources_recovered']['rss_bytes'],
        'idle_fds': report['resources_empty']['open_fds'],
        'recovered_fds': report['resources_recovered']['open_fds'],
        'php_peak_allocated_bytes': server['php_peak_allocated_bytes'],
    }
    require(metrics['idle_fds'] == metrics['recovered_fds'], 'FD recovery mismatch')
    if n:
        require(report['channel_recipients_per_round'] == n, 'Unexpected fanout recipients')
        validate_stats(report['handshake_ms'], n)
        validate_stats(report['login_ms'], n)
        metrics.update(connected_rss_bytes=report['resources_connected']['rss_bytes'],
                       connected_cpu_percent_one_core=report['idle_connected']['cpu_percent_one_core'],
                       connected_fds=report['resources_connected']['open_fds'],
                       after_load_rss_bytes=report['resources_after_load']['rss_bytes'])
        for phase in PHASES:
            v = report[phase]
            require(type(v['requests']) is int and 0 < v['requests'] <= cap*n, 'Invalid request count')
            validate_stats(v['latency_ms'], v['requests'])
            require(number(v['requests_per_second']) and v['requests_per_second'] > 0, 'Invalid throughput')
            metrics[f'{phase}_rps'] = v['requests_per_second']
            metrics[f'{phase}_cpu_percent_one_core'] = v['cpu_percent_one_core']
            if recheck:
                require(v['peers_at_request_cap'] == 0, 'Recheck phase reached request cap')
                require(number(v['load_elapsed_s']) and v['load_elapsed_s'] >= 7.9,
                        'Recheck phase ended too early')
                for key in ('server_cpu_us_per_request', 'client_cpu_us_per_request'):
                    require(number(v[key]) and v[key] > 0, 'Invalid CPU cost per request')
                    metrics[f'{phase}_{key}'] = v[key]
                for key in ('host_loadavg_before', 'host_loadavg_after'):
                    require(len(v[key]) == 3 and all(number(x) for x in v[key]), 'Invalid host load average')

            for k in ('p50', 'p95', 'p99', 'max'):
                metrics[f'{phase}_{k}_ms'] = v['latency_ms'][k]
        for field in ('channel_fanout_ms', 'handshake_ms', 'login_ms'):
            validate_stats(report[field], 100 if field == 'channel_fanout_ms' else n)
            for k in ('p50', 'p95', 'p99', 'max'):
                metrics[f'{field}_{k}'] = report[field][k]
        validate_stats(server['loop_lag_ms'])
        for k in ('p50', 'p95', 'p99', 'max'):
            metrics[f'loop_lag_ms_{k}'] = server['loop_lag_ms'][k]
    else:
        require(server['loop_lag_ms']['samples'] == 0, 'Unexpected idle probe')
    require(all(number(v) for v in metrics.values()), 'Invalid numeric metric')
    return metrics


def summarize(output, work, baseline, candidate, maximum, preset='standard'):
    require(preset in ('standard', 'recheck'), 'Unknown comparison preset')
    recheck = preset == 'recheck'
    require(not recheck or maximum == 500, 'Recheck requires maximum 500')
    rounds = 4 if recheck else 3
    variants = VARIANTS[:2] if recheck else VARIANTS
    sizes = (10, 500) if recheck else (0, 1, 10, 100, 500)
    refs = {'baseline': baseline, 'candidate': candidate}
    lock = (work / 'baseline/composer.lock').read_bytes()
    require(lock == (work / 'candidate/composer.lock').read_bytes(), 'Different locks')
    data = json.loads(lock)
    packages = {p['name']: {'version': p['version'],
                            'reference': p.get('source', {}).get('reference') or p.get('dist', {}).get('reference')}
                for p in data['packages'] + data.get('packages-dev', [])}
    runner_sha = digest(work / 'candidate/benchmarks/run.py')
    server_sha = digest(work / 'candidate/benchmarks/server.php')
    facades = {name: digest(work / name / 'src/OWebsocket.php') for name in refs}
    result = {'refs': refs, 'lock_sha256': hashlib.sha256(lock).hexdigest(), 'packages': packages,
              'runner_sha256': runner_sha, 'server_sha256': server_sha, 'facade_sha256': facades,
              'rounds': rounds, 'maximum_connections': maximum, 'preset': preset,
              'sampling': f'{rounds} independent child processes per variant/size; median of per-run metrics; raw reports retained',
              'cases': {}}
    environment = None
    for n in sizes:
        if n > maximum:
            continue
        case = {}
        settings = None
        for variant in variants:
            name, profile = variant.split('-')
            observations = []
            for round_no in range(1, rounds + 1):
                file = output / f'{variant}-{n}-{round_no}.json'
                report = json.loads(file.read_text())
                server, args = report['server'], report['arguments']
                cap = 40000 if recheck and n == 10 else 2000
                expected = {'connections': n, 'seconds': 8 if recheck else 3, 'idle_seconds': 3 if n else 5,
                            'max_requests_per_peer': cap, 'fanout_rounds': 100, 'probe_ms': 100 if n else 0,
                            'extension_profile': profile, 'comparison_input': True, 'soak_cycles': 0}
                require(all(args[key] == value for key, value in expected.items()), f'Unexpected args: {file.name}')
                require(report['runner_sha256'] == runner_sha and server['server_sha256'] == server_sha
                        and server['facade_sha256'] == facades[name] and server['extension_profile'] == profile,
                        f'Unexpected source/profile: {file.name}')
                diag = server['diagnostics_after_stop']
                require(server['plugin_errors'] == 0 and not diag['running'] and not diag['stopping']
                        and diag['actions'] == 4 and all(diag[key] == 0 for key in CLEAN_KEYS),
                        f'Errors or leaked state: {file.name}')
                env = {key: server[key] for key in ('php', 'php_binary', 'loop', 'memory_limit', 'opcache_cli', 'packages')}
                env.update({key: report[key] for key in ('platform', 'python', 'logical_cpus')})
                if environment is None:
                    environment = env
                require(environment == env, 'Different benchmark environments')
                require(all(packages[key]['version'] == version for key, version in server['packages'].items()),
                        'Installed package does not match lock')
                if settings is None:
                    settings = server['settings']
                require(settings == server['settings'], 'Different server settings for same size')
                observations.append(report_metrics(report, n, cap, recheck))
            case[variant] = {key: {'round_values': [v[key] for v in observations],
                                   'median': statistics.median(v[key] for v in observations)}
                             for key in observations[0]}
        before, after = case['baseline-legacy'], case['candidate-legacy']
        deltas = {}
        # Positive = regression: lower throughput or higher latency (not the same formula).
        for key in before:
            if key.endswith('_rps'):
                deltas[key] = 100 * (1 - after[key]['median'] / before[key]['median'])
            elif key.endswith(('_ms', '_p50', '_p95', '_p99', '_cpu_us_per_request')):
                if before[key]['median'] > 0:
                    deltas[key] = 100 * (after[key]['median'] / before[key]['median'] - 1)
        case['legacy_regression_percent'] = deltas
        if recheck:
            # Pair within the same round/size, alternating AB/BA process order.
            paired = {}
            for key in deltas:
                b, a = before[key]['round_values'], after[key]['round_values']
                if any(v <= 0 for v in b):
                    continue
                sign = -1 if key.endswith('_rps') else 1
                values = [sign * 100 * (y / x - 1) for x, y in zip(b, a)]
                paired[key] = {'round_values': values, 'median': statistics.median(values)}
            case['paired_legacy_regression_percent'] = paired

        result['cases'][str(n)] = case
    result['environment'] = environment
    return result


def main():
    output, work = map(Path, sys.argv[1:3])
    summary = summarize(output, work, sys.argv[3], sys.argv[4], int(sys.argv[5]), sys.argv[6] if len(sys.argv) > 6 else 'standard')
    with (output / 'summary.json').open('x') as out:
        json.dump(summary, out, indent=2, allow_nan=False)
        out.write('\n')


if __name__ == '__main__':
    main()
