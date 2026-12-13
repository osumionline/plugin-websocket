#!/usr/bin/env python3
"""Stability harness checks using synthetic reports and a fake peer."""
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import AsyncMock

import run

spec = importlib.util.spec_from_file_location('stability', Path(__file__).with_name('summarize-extension-stability.py'))
stability = importlib.util.module_from_spec(spec)
spec.loader.exec_module(stability)


class StrictSoakInputTests(unittest.IsolatedAsyncioTestCase):
    async def test_wide_strict_contract(self):
        for profile in ('strict', 'combined'):
            peer = AsyncMock()
            expected = {'status': 'error', 'error': 'unknown_action'}
            if profile == 'combined':
                expected['meta'] = {'requestId': 'bench-wide'}
            peer.receive.side_effect = [expected, {'status': 'error', 'error': 'bad_request'},
                                        {'status': 'error', 'error': 'invalid_json'}]
            self.assertEqual(await run.check_strict_soak_contract(peer, profile), 3)
            valid, duplicate, malformed = [c.args[0] for c in peer.send_raw.await_args_list]
            for payload in (valid, duplicate, malformed):
                self.assertGreater(len(payload.encode()), 64000)
                self.assertLessEqual(len(payload.encode()), 65535)
            self.assertEqual(len(json.loads(valid)['data']['items']), 31990)
            self.assertEqual(duplicate.count('"duplicate"'), 2)
            with self.assertRaises(json.JSONDecodeError):
                json.loads(malformed)

    async def test_wide_contract_rejects_bad_correlation(self):
        peer = AsyncMock()
        peer.receive.return_value = {'status': 'error', 'error': 'unknown_action'}
        with self.assertRaisesRegex(RuntimeError, 'near-limit strict JSON'):
            await run.check_strict_soak_contract(peer, 'combined')

    def test_fd_recovery_check(self):
        run.require_recovered_fds({'open_fds': 5}, {'open_fds': 5})
        with self.assertRaisesRegex(RuntimeError, 'Soak FD recovery mismatch'):
            run.require_recovered_fds({'open_fds': 5}, {'open_fds': 6})


def php_snapshot(peers, probe, joined, forced=False):
    diag = dict(running=True, stopping=False, connections=peers, associated_connections=peers,
                users=peers, tcp_connections=peers, upgraded_connections=peers,
                awaiting_first_validation=0, channels=int(joined), channel_memberships=peers if joined else 0,
                timers=int(probe > 0), actions=4)
    result = {'diagnostics': diag, 'gc_enabled': True, 'php_used_bytes': 100, 'php_allocated_bytes': 200,
              'gc_status': {'runs': 1, 'roots': 2, 'collected': 3}}
    if forced:
        result.update(gc_collected_cycles=3, php_used_after_gc_bytes=90,
                      gc_status_after={'runs': 2, 'roots': 0, 'collected': 6})
    return result


def resources(fds, rss=1000):
    return {'open_fds': fds, 'rss_bytes': rss}


class StabilitySummaryTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name) / 'candidate'
        self.output = Path(tmp.name) / 'results'
        self.output.mkdir()
        for folder in ('src', 'benchmarks'):
            (self.root / folder).mkdir(parents=True)
        for file in ('src/OWebsocket.php', 'benchmarks/run.py', 'benchmarks/server.php'):
            (self.root / file).write_text(file)
        packages = {'osumionline/framework': '9.12.1', 'cboden/ratchet': 'v0.4.4'}
        (self.root / 'composer.lock').write_text(json.dumps({'packages': [{'name': name, 'version': version}
                                                                          for name, version in packages.items()]}))
        self.lock_sha = stability.digest(self.root / 'composer.lock')
        for name, (peers, count, seconds, idle, interval, probe, forced) in stability.PROFILES.items():
            report = {
                'arguments': {'connections': peers, 'soak_cycles': count, 'soak_seconds': seconds,
                              'idle_seconds': idle, 'soak_interval': interval, 'probe_ms': probe,
                              'soak_gc': forced, 'extension_profile': 'combined', 'comparison_input': True},
                'git_commit': 'candidate', 'git_dirty': False, 'runner_sha256': stability.digest(self.root / 'benchmarks/run.py'),
                'platform': 'Linux', 'python': '3.13', 'logical_cpus': 2,
                'server': {'server_sha256': stability.digest(self.root / 'benchmarks/server.php'),
                           'facade_sha256': stability.digest(self.root / 'src/OWebsocket.php'),
                           'extension_profile': 'combined', 'php': '8.6.0', 'php_binary': '/php', 'loop': 'Loop',
                           'memory_limit': '128M', 'opcache_cli': '0', 'packages': packages, 'plugin_errors': 0,
                           'diagnostics_after_stop': dict.fromkeys(stability.CLEAN_KEYS, 0) | {
                               'running': False, 'stopping': False, 'actions': 4},
                           'php_peak_allocated_bytes': 400, 'loop_lag_ms': {'samples': int(probe > 0)}},
                'resources_empty': resources(5), 'resources_recovered': resources(5),
                'idle_empty': {'cpu_percent_one_core': 0}, 'recovery': {'cpu_percent_one_core': 0},
            }
            if count:
                report['soak'] = {'baseline': resources(5), 'cycles': [{
                    'cycle': i, 'before_connect': resources(5), 'active_after': resources(5+peers),
                    'after_recovery': resources(5, 1000+i), 'initial_php': php_snapshot(peers, probe, False),
                    'joined_php': php_snapshot(peers, probe, True), 'final_php': php_snapshot(peers, probe, True, forced),
                    'input_contract_checks': 5, 'dispatcher_error_replies': peers,
                    'fanout_ms': {'samples': 2}, 'requests': {'samples': peers*3}, 'notifications': peers*2,
                    'heartbeat_pings': {'min': 1 if seconds >= 65 else 0, 'total': peers if seconds >= 65 else 0},
                    'connected': {'cpu_percent_one_core': 0.1},
                } for i in range(1, count+1)]}
            (self.output / f'{name}.json').write_text(json.dumps(report))

    def aggregate(self):
        return stability.summarize(self.output, self.root, 'candidate', self.lock_sha)

    def change_report(self, name, callback):
        path = self.output / f'{name}.json'
        report = json.loads(path.read_text())
        callback(report)
        path.write_text(json.dumps(report))

    def test_summary_retains_per_cycle_observations(self):
        result = self.aggregate()['profiles']
        self.assertEqual(set(result), set(stability.PROFILES))
        self.assertEqual(result['idle']['recovered_fds'], 5)
        self.assertEqual(result['soak-500']['total_dispatcher_error_replies'], 1500)
        self.assertEqual(result['soak-500']['total_notifications'], 3000)
        self.assertEqual(result['churn-natural']['recovered_rss_bytes_last_minus_first'], 19)
        self.assertNotIn('total_explicit_gc_collected_cycles', result['churn-natural'])
        self.assertEqual(result['churn-explicit-gc']['total_explicit_gc_collected_cycles'], 60)

    def test_rejects_fd_leak(self):
        self.change_report('soak-500', lambda r: r['soak']['cycles'][1]['after_recovery'].update(open_fds=6))
        with self.assertRaisesRegex(RuntimeError, 'Soak FD mismatch'):
            self.aggregate()

    def test_rejects_incomplete_soak(self):
        self.change_report('soak-100', lambda r: r['soak']['cycles'].pop())
        with self.assertRaisesRegex(RuntimeError, 'Incomplete soak'):
            self.aggregate()

    def test_rejects_missing_heartbeat(self):
        self.change_report('soak-100', lambda r: r['soak']['cycles'][0]['heartbeat_pings'].update(min=0))
        with self.assertRaisesRegex(RuntimeError, 'Missing heartbeat'):
            self.aggregate()

    def test_rejects_unexpected_gc(self):
        self.change_report('churn-natural', lambda r: r['soak']['cycles'][0]['final_php'].update(gc_collected_cycles=1))
        with self.assertRaisesRegex(RuntimeError, 'Unexpected explicit GC invocation'):
            self.aggregate()

    def test_rejects_wrong_contract_count(self):
        self.change_report('churn-natural', lambda r: r['soak']['cycles'][0].update(input_contract_checks=4))
        with self.assertRaisesRegex(RuntimeError, 'Incomplete input/error checks'):
            self.aggregate()

    def test_rejects_wrong_source(self):
        self.change_report('idle', lambda r: r.update(git_commit='other'))
        with self.assertRaisesRegex(RuntimeError, 'Unexpected source/profile'):
            self.aggregate()

    def test_rejects_lock_change(self):
        (self.root / 'composer.lock').write_text('{}')
        with self.assertRaisesRegex(RuntimeError, 'Composer lock changed'):
            self.aggregate()


if __name__ == '__main__':
    unittest.main()
