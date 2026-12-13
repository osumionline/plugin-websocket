#!/usr/bin/env python3
"""Validate the bounded combined-profile stability reports; never infer leak freedom."""
import hashlib
import json
import sys
from pathlib import Path

# name: (peers, cycles, connected seconds, idle seconds, interval, probe ms, explicit GC)
PROFILES = {
    'idle': (0, 0, 75, 60, 5, 0, False),
    'soak-100': (100, 5, 75, 5, 5, 100, False),
    'soak-500': (500, 3, 75, 5, 5, 100, False),
    'churn-natural': (10, 20, 10, 2, 5, 0, False),
    'churn-explicit-gc': (10, 20, 10, 2, 5, 0, True),
}
CLEAN_KEYS = ('connections', 'associated_connections', 'users', 'timers', 'tcp_connections',
              'upgraded_connections', 'awaiting_first_validation', 'channels', 'channel_memberships')


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def cycle_metrics(cycle, number, peers, probe, seconds, forced, initial_fds):
    require(cycle['cycle'] == number, 'Unexpected cycle number')
    require(cycle['before_connect']['open_fds'] == initial_fds
            and cycle['after_recovery']['open_fds'] == initial_fds
            and cycle['active_after']['open_fds'] == initial_fds + peers, 'Soak FD mismatch')
    require(cycle['input_contract_checks'] == 5 and cycle['dispatcher_error_replies'] == peers,
            'Incomplete input/error checks')
    for key, joined in (('initial_php', False), ('joined_php', True), ('final_php', True)):
        snapshot = cycle[key]
        expected = dict(running=True, stopping=False, connections=peers, associated_connections=peers,
                        users=peers, tcp_connections=peers, upgraded_connections=peers,
                        awaiting_first_validation=0, channels=int(joined),
                        channel_memberships=peers if joined else 0, timers=int(probe > 0), actions=4)
        require(snapshot['diagnostics'] == expected, 'Unexpected live diagnostics')
        require(snapshot['gc_enabled'] is True, 'Natural PHP GC is not enabled')
        require(('gc_collected_cycles' in snapshot) == (forced and key == 'final_php'),
                'Unexpected explicit GC invocation')
    final = cycle['final_php']
    fanouts = cycle['fanout_ms']['samples']
    require(fanouts > 0 and cycle['notifications'] == peers * fanouts
            and cycle['requests']['samples'] == peers * (fanouts + 1), 'Unexpected paced activity count')
    pings = cycle['heartbeat_pings']
    if seconds >= 65:
        require(pings['min'] >= 1, 'Missing heartbeat during long cycle')
    metrics = {
        'cycle': number,
        'before_connect_rss_bytes': cycle['before_connect']['rss_bytes'],
        'active_rss_bytes': cycle['active_after']['rss_bytes'],
        'recovered_rss_bytes': cycle['after_recovery']['rss_bytes'],
        'recovered_fds': cycle['after_recovery']['open_fds'],
        'initial_php_used_bytes': cycle['initial_php']['php_used_bytes'],
        'final_php_used_bytes': final['php_used_bytes'],
        'final_php_allocated_bytes': final['php_allocated_bytes'],
        'gc_runs': final['gc_status']['runs'],
        'gc_roots': final['gc_status']['roots'],
        'gc_collected': final['gc_status']['collected'],
        'action_replies': cycle['requests']['samples'],
        'notifications': cycle['notifications'],
        'dispatcher_error_replies': cycle['dispatcher_error_replies'],
        'input_contract_checks': cycle['input_contract_checks'],
        'heartbeat_pings': pings['total'],
        'action_latency_ms': cycle['requests'],
        'fanout_latency_ms': cycle['fanout_ms'],
        'connected_cpu_percent_one_core': cycle['connected']['cpu_percent_one_core'],
    }
    if forced:
        metrics.update(gc_collected_cycles=final['gc_collected_cycles'],
                       php_used_after_gc_bytes=final['php_used_after_gc_bytes'],
                       gc_runs_after=final['gc_status_after']['runs'],
                       gc_roots_after=final['gc_status_after']['roots'])
    return metrics


def summarize(output, root, ref, lock_sha):
    require(digest(root / 'composer.lock') == lock_sha, 'Composer lock changed during stability run')
    lock = json.loads((root / 'composer.lock').read_text())
    packages = {p['name']: p['version'] for p in lock['packages']}
    runner_sha = digest(root / 'benchmarks/run.py')
    server_sha = digest(root / 'benchmarks/server.php')
    facade_sha = digest(root / 'src/OWebsocket.php')
    result = {'git_commit': ref, 'lock_sha256': lock_sha, 'runner_sha256': runner_sha,
              'server_sha256': server_sha, 'facade_sha256': facade_sha, 'profiles': {}}
    environment = None
    for name, (peers, count, seconds, idle, interval, probe, forced) in PROFILES.items():
        report = json.loads((output / f'{name}.json').read_text())
        args, server = report['arguments'], report['server']
        expected = {'connections': peers, 'soak_cycles': count, 'soak_seconds': seconds,
                    'idle_seconds': idle, 'soak_interval': interval, 'probe_ms': probe,
                    'soak_gc': forced, 'extension_profile': 'combined', 'comparison_input': True}
        require(all(args[key] == value for key, value in expected.items()), f'Unexpected arguments: {name}')
        require(report['git_commit'] == ref and report['git_dirty'] is False
                and report['runner_sha256'] == runner_sha and server['server_sha256'] == server_sha
                and server['facade_sha256'] == facade_sha and server['extension_profile'] == 'combined',
                f'Unexpected source/profile: {name}')
        env = {key: server[key] for key in ('php', 'php_binary', 'loop', 'memory_limit', 'opcache_cli', 'packages')}
        env.update({key: report[key] for key in ('platform', 'python', 'logical_cpus')})
        if environment is None:
            environment = env
        require(environment == env and env['packages']['osumionline/framework'] == '9.12.1'
                and all(packages[k] == v for k, v in env['packages'].items()), 'Unexpected dependency/environment')
        diag = server['diagnostics_after_stop']
        require(server['plugin_errors'] == 0 and not diag['running'] and not diag['stopping']
                and diag['actions'] == 4 and all(diag[key] == 0 for key in CLEAN_KEYS), 'Errors or leaked state')
        initial = report['resources_empty']
        profile = {'connections': peers, 'cycles': count, 'explicit_gc': forced,
                   'initial_rss_bytes': initial['rss_bytes'], 'initial_fds': initial['open_fds'],
                   'idle_cpu_percent_one_core': report['idle_empty']['cpu_percent_one_core'],
                   'php_peak_allocated_bytes': server['php_peak_allocated_bytes'],
                   'loop_lag_ms': server['loop_lag_ms']}
        if not count:
            recovered = report['resources_recovered']
            require(recovered['open_fds'] == initial['open_fds'] and server['loop_lag_ms']['samples'] == 0,
                    'Idle FD/probe mismatch')
            profile.update(recovered_rss_bytes=recovered['rss_bytes'], recovered_fds=recovered['open_fds'],
                           recovery_cpu_percent_one_core=report['recovery']['cpu_percent_one_core'])
        else:
            soak = report['soak']
            require(len(soak['cycles']) == count and soak['baseline']['open_fds'] == initial['open_fds'],
                    'Incomplete soak or initial FD mismatch')
            cycles = [cycle_metrics(c, i, peers, probe, seconds, forced, initial['open_fds'])
                      for i, c in enumerate(soak['cycles'], 1)]
            profile['observations'] = cycles
            for key in ('action_replies', 'notifications', 'dispatcher_error_replies', 'input_contract_checks', 'heartbeat_pings'):
                profile['total_' + key] = sum(c[key] for c in cycles)
            # Descriptive, not an automatic leak threshold. PHP memory is measured
            # while connected; the RSS recovery samples are after disconnect.
            for key in ('recovered_rss_bytes', 'final_php_used_bytes'):
                profile[key + '_last_minus_first'] = cycles[-1][key] - cycles[0][key]
            if forced:
                profile['php_used_after_gc_bytes_last_minus_first'] = (
                    cycles[-1]['php_used_after_gc_bytes'] - cycles[0]['php_used_after_gc_bytes'])
                profile['total_explicit_gc_collected_cycles'] = sum(c['gc_collected_cycles'] for c in cycles)
        result['profiles'][name] = profile
    result['environment'] = environment
    return result


def main():
    output, root = map(Path, sys.argv[1:3])
    result = summarize(output, root, sys.argv[3], sys.argv[4])
    with (output / 'summary.json').open('x') as out:
        json.dump(result, out, indent=2, allow_nan=False)
        out.write('\n')


if __name__ == '__main__':
    main()
