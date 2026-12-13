#!/usr/bin/env python3
"""Local tests of the benchmark harness, not a WebSocket plugin integration test."""
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import AsyncMock

import run

spec = importlib.util.spec_from_file_location('summary', Path(__file__).with_name('summarize-network-comparison.py'))
summary = importlib.util.module_from_spec(spec)
spec.loader.exec_module(summary)


class InputTests(unittest.IsolatedAsyncioTestCase):
    async def test_original_and_comparison_input(self):
        # Avoid starting a reader task: test the serialization used by send().
        peer = object.__new__(run.Peer)
        peer.request_ids = False
        peer.request_sequence = 0
        peer.send_raw = AsyncMock()
        self.assertIsNone(await peer.send('counter', {'number': 1}))
        self.assertEqual(json.loads(peer.send_raw.call_args.args[0]), {'action': 'counter', 'data': {'number': 1}})
        peer.request_ids = True
        data = {'number': 2}
        self.assertEqual(await peer.send('counter', data), 'bench-1')
        self.assertEqual(await peer.send('counter', data), 'bench-2')
        self.assertEqual(json.loads(peer.send_raw.call_args.args[0])['data'], {'number': 2, 'requestId': 'bench-2'})
        self.assertEqual(data, {'number': 2})

    async def test_error_validation(self):
        peer = AsyncMock()
        peer.send.return_value = 'bench-1'
        peer.receive.return_value = {'status': 'error', 'error': 'unknown_action', 'meta': {'requestId': 'bench-1'}}
        await run.correlated_error(peer, 'combined')
        peer.receive.return_value['meta']['requestId'] = 'another-id'
        with self.assertRaises(RuntimeError):
            await run.correlated_error(peer, 'combined')
        peer.receive.return_value = {'status': 'error', 'error': 'unknown_action'}
        await run.correlated_error(peer, 'legacy')
        with self.assertRaises(RuntimeError):
            await run.correlated_error(peer, 'correlation')

    async def test_duplicate_and_malformed_checks(self):
        for profile in ('legacy', 'correlation', 'strict', 'detailed', 'combined'):
            peer = AsyncMock()
            code = 'bad_request' if profile in ('strict', 'combined') else 'unknown_action'
            peer.receive.side_effect = [{'status': 'error', 'error': code}, {'status': 'error', 'error': 'invalid_json'}]
            await run.check_input_contract(peer, profile)
            self.assertEqual(peer.send_raw.await_count, 2)


def latency(count):
    return {'samples': count, 'p50': 1., 'p95': 2., 'p99': 3., 'max': 4.}


class SummaryTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        root = Path(self.tmp.name)
        self.work = root / 'work'
        self.output = root / 'output'
        self.output.mkdir()
        for name in ('baseline', 'candidate'):
            install = self.work / name
            for folder in ('src', 'benchmarks'):
                (install / folder).mkdir(parents=True)
            (install / 'src/OWebsocket.php').write_text(name)
            (install / 'benchmarks/run.py').write_text('runner')
            (install / 'benchmarks/server.php').write_text('server')
            (install / 'composer.lock').write_text('{"packages":[{"name":"example/framework","version":"1.0"}]}')
        for n in (0, 1, 10):
            for variant in summary.VARIANTS:
                name, profile = variant.split('-')
                install = self.work / name
                for round_no in range(1, 4):
                    report = {
                        'arguments': {'connections': n, 'seconds': 3, 'idle_seconds': 3 if n else 5,
                                      'max_requests_per_peer': 2000, 'fanout_rounds': 100, 'probe_ms': 100 if n else 0,
                                      'extension_profile': profile, 'comparison_input': True, 'soak_cycles': 0},
                        'runner_sha256': summary.digest(install / 'benchmarks/run.py'),
                        'platform': 'Linux', 'python': '3.11', 'logical_cpus': 2,
                        'idle_empty': {'cpu_percent_one_core': 0}, 'idle_connected': {'cpu_percent_one_core': 0.1},
                        'resources_empty': {'rss_bytes': 100, 'open_fds': 5},
                        'resources_recovered': {'rss_bytes': 120, 'open_fds': 5},
                        'resources_connected': {'rss_bytes': 110, 'open_fds': 5+n},
                        'resources_after_load': {'rss_bytes': 130, 'open_fds': 5+n},
                        'channel_recipients_per_round': n, 'channel_fanout_ms': latency(100),
                        'handshake_ms': latency(n), 'login_ms': latency(n),
                        'server': {'extension_profile': profile, 'facade_sha256': summary.digest(install / 'src/OWebsocket.php'),
                                   'server_sha256': summary.digest(install / 'benchmarks/server.php'),
                                   'php': '8.6.0', 'php_binary': '/php', 'loop': 'Loop', 'memory_limit': '128M',
                                   'opcache_cli': '0', 'packages': {'example/framework': '1.0'}, 'settings': {'capacity': n},
                                   'plugin_errors': 0, 'php_peak_allocated_bytes': 200,
                                   'loop_lag_ms': latency(20) if n else {'samples': 0},
                                   'diagnostics_after_stop': dict.fromkeys(summary.CLEAN_KEYS, 0) | {'running': False, 'stopping': False, 'actions': 4}},
                    }
                    for phase in summary.PHASES:
                        report[phase] = {'requests': 5, 'latency_ms': latency(5),
                                         'requests_per_second': (100 if name == 'baseline' else 90) + round_no - 2,
                                         'cpu_percent_one_core': 10}
                    (self.output / f'{variant}-{n}-{round_no}.json').write_text(json.dumps(report))

    def aggregate(self):
        return summary.summarize(self.output, self.work, 'base', 'head', 10)

    def change_report(self, callback):
        path = self.output / 'candidate-combined-10-2.json'
        report = json.loads(path.read_text())
        callback(report)
        path.write_text(json.dumps(report))

    def test_summary_and_regression_sign(self):
        result = self.aggregate()
        self.assertEqual(set(result['cases']), {'0', '1', '10'})
        self.assertEqual(result['cases']['1']['candidate-legacy']['counter_rps']['median'], 90)
        self.assertAlmostEqual(result['cases']['1']['legacy_regression_percent']['counter_rps'], 10)
        self.assertEqual(result['cases']['1']['legacy_regression_percent']['counter_p99_ms'], 0)

    def test_rejects_leaked_fd(self):
        self.change_report(lambda r: r['resources_recovered'].update(open_fds=6))
        with self.assertRaisesRegex(RuntimeError, 'FD recovery mismatch'):
            self.aggregate()

    def test_rejects_plugin_errors(self):
        self.change_report(lambda r: r['server'].update(plugin_errors=1))
        with self.assertRaisesRegex(RuntimeError, 'Errors or leaked state'):
            self.aggregate()

    def test_rejects_different_source(self):
        self.change_report(lambda r: r['server'].update(facade_sha256='wrong'))
        with self.assertRaisesRegex(RuntimeError, 'Unexpected source/profile'):
            self.aggregate()

    def test_rejects_wrong_fanout_count(self):
        self.change_report(lambda r: r.update(channel_recipients_per_round=9))
        with self.assertRaisesRegex(RuntimeError, 'Unexpected fanout recipients'):
            self.aggregate()

    def test_rejects_environment_mismatch(self):
        self.change_report(lambda r: r['server'].update(php='8.5.13'))
        with self.assertRaisesRegex(RuntimeError, 'Different benchmark environments'):
            self.aggregate()


if __name__ == '__main__':
    unittest.main()
