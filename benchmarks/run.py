#!/usr/bin/env python3
"""Local-only, bounded WebSocket benchmark (Linux; standard library)."""
import argparse
import asyncio
import base64
import hashlib
import json
import math
import os
import platform
import re
import socket
import struct
import subprocess
import tempfile
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
TIMEOUT = 10


def stats(values):
    ordered = sorted(values)
    if not ordered:
        return {"samples": 0, "p50": None, "p95": None, "p99": None, "max": None}
    return {"samples": len(ordered), **{
        f"p{p}": ordered[max(0, math.ceil(len(ordered) * p / 100) - 1)] for p in (50, 95, 99)
    }, "max": ordered[-1]}


def frame(opcode, payload):
    mask = os.urandom(4)
    length = len(payload)
    if length <= 125:
        header = bytes((0x80 | opcode, 0x80 | length))
    elif length <= 65535:
        header = bytes((0x80 | opcode, 0xfe)) + struct.pack('!H', length)
    else:
        raise ValueError('Benchmark payload too large')
    return header + mask + bytes(b ^ mask[i % 4] for i, b in enumerate(payload))


class Peer:
    def __init__(self, reader, writer, request_ids=False):
        self.reader, self.writer = reader, writer
        self.queue = asyncio.Queue(maxsize=8)
        self.ping_count = 0
        self.request_ids = request_ids
        self.request_sequence = 0
        self.task = asyncio.create_task(self.read())

    @classmethod
    async def connect(cls, port, request_ids=False):
        reader, writer = await asyncio.wait_for(asyncio.open_connection('127.0.0.1', port, limit=8192), TIMEOUT)
        try:
            writer.get_extra_info('socket').setsockopt(socket.IPPROTO_TCP, socket.TCP_NODELAY, 1)
            key = base64.b64encode(os.urandom(16)).decode()
            writer.write((f'GET /benchmark HTTP/1.1\r\nHost: localhost:{port}\r\n'
                          f'Upgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {key}\r\n'
                          'Sec-WebSocket-Version: 13\r\nOrigin: https://benchmark.example.test\r\n\r\n').encode())
            await asyncio.wait_for(writer.drain(), TIMEOUT)
            raw = await asyncio.wait_for(reader.readuntil(b'\r\n\r\n'), TIMEOUT)
            lines = raw.decode('ascii').split('\r\n')
            accept = base64.b64encode(hashlib.sha1((key + '258EAFA5-E914-47DA-95CA-C5AB0DC85B11').encode()).digest()).decode()
            headers = dict(line.split(':', 1) for line in lines[1:] if ':' in line)
            headers = {k.lower(): v.strip() for k, v in headers.items()}
            if not re.match(r'^HTTP/1\.[01] 101\b', lines[0]) or headers.get('sec-websocket-accept') != accept:
                raise RuntimeError(f'Handshake failed: {lines[0]}')
            return cls(reader, writer, request_ids)
        except BaseException:
            writer.close()
            await writer.wait_closed()
            raise

    async def read(self):
        try:
            while True:
                first, second = await self.reader.readexactly(2)
                if first & 0xf0 != 0x80 or second & 0x80:
                    raise RuntimeError('Unexpected server frame flags')
                size = second & 0x7f
                if size == 126:
                    size = struct.unpack('!H', await self.reader.readexactly(2))[0]
                elif size == 127:
                    raise RuntimeError('Oversized server frame')
                if size > 4096:
                    raise RuntimeError('Oversized benchmark response')
                payload = await self.reader.readexactly(size)
                op = first & 0xf
                if op == 9:
                    self.ping_count += 1
                    self.writer.write(frame(10, payload))
                    await asyncio.wait_for(self.writer.drain(), TIMEOUT)
                elif op == 1:
                    self.queue.put_nowait(json.loads(payload))
                elif op == 8:
                    raise RuntimeError('Server closed connection')
                else:
                    raise RuntimeError(f'Unexpected server opcode {op}')
        except asyncio.CancelledError:
            raise
        except Exception as exc:
            # Keep failures observable even if no request is currently pending.
            self.failure = exc
            if not self.queue.full():
                self.queue.put_nowait(exc)

    async def send(self, action, data):
        request_id = None
        if self.request_ids:
            self.request_sequence += 1
            request_id = f'bench-{self.request_sequence}'
            data = dict(data, requestId=request_id)
        await self.send_raw(json.dumps({'action': action, 'data': data}, separators=(',', ':')))
        return request_id

    async def send_raw(self, payload):
        self.writer.write(frame(1, payload.encode()))
        await asyncio.wait_for(self.writer.drain(), TIMEOUT)

    async def receive(self):
        if hasattr(self, 'failure'):
            raise self.failure
        response = await asyncio.wait_for(self.queue.get(), TIMEOUT)
        if isinstance(response, Exception):
            raise response
        return response

    async def request(self, action, data):
        await self.send(action, data)
        return await self.receive()

    async def close(self):
        self.task.cancel()
        await asyncio.gather(self.task, return_exceptions=True)
        self.writer.close()
        try:
            await asyncio.wait_for(self.writer.wait_closed(), 2)
        except (OSError, asyncio.TimeoutError):
            pass


def sample(pid):
    # /proc stat after the last ')' starts with field 3 (state).
    fields = Path(f'/proc/{pid}/stat').read_text().rsplit(')', 1)[1].split()
    return {'at': time.monotonic(), 'cpu_s': (int(fields[11]) + int(fields[12])) / os.sysconf('SC_CLK_TCK'),
            'rss_bytes': int(fields[21]) * os.sysconf('SC_PAGE_SIZE')}


def phase(before, after):
    elapsed = after['at'] - before['at']
    return {'elapsed_s': elapsed, 'cpu_percent_one_core': 100 * (after['cpu_s'] - before['cpu_s']) / elapsed,
            'rss_before_bytes': before['rss_bytes'], 'rss_after_bytes': after['rss_bytes']}


async def correlated_error(peer, profile):
    request_id = await peer.send('missing-benchmark-action', {})
    expected = {'status': 'error', 'error': 'unknown_action'}
    if profile in ('correlation', 'combined'):
        if request_id is None:
            raise RuntimeError('Missing benchmark request identifier')
        expected['meta'] = {'requestId': request_id}
    if await peer.receive() != expected:
        raise RuntimeError('Unexpected dispatcher error or correlation')


async def check_input_contract(peer, profile):
    # Not timed: identical duplicate and malformed input in all comparison profiles.
    await peer.send_raw('{"action":"missing-benchmark-action","data":{"requestId":"bench-duplicate","x":1,"x":2}}')
    code = 'bad_request' if profile in ('strict', 'combined') else 'unknown_action'
    if await peer.receive() != {'status': 'error', 'error': code}:
        raise RuntimeError('Unexpected duplicate handling')
    await peer.send_raw('{')
    if await peer.receive() != {'status': 'error', 'error': 'invalid_json'}:
        raise RuntimeError('Unexpected malformed JSON handling')


async def check_strict_soak_contract(peer, profile):
    """One bounded near-limit document per case, outside the paced measurements."""
    prefix = '{"action":"missing-benchmark-action","data":{"requestId":"bench-wide","items":['
    body = prefix + ','.join(['0'] * 31990) + ']'
    expected = {'status': 'error', 'error': 'unknown_action'}
    if profile == 'combined':
        expected['meta'] = {'requestId': 'bench-wide'}
    cases = (
        (body + '}}', expected),
        (body + ',"duplicate":1,"duplicate":2}}', {'status': 'error', 'error': 'bad_request'}),
        (body + '}', {'status': 'error', 'error': 'invalid_json'}),
    )
    for payload, response in cases:
        await peer.send_raw(payload)
        if await peer.receive() != response:
            raise RuntimeError('Unexpected near-limit strict JSON handling')
    return len(cases)


def require_recovered_fds(baseline, snapshot):
    if snapshot['open_fds'] != baseline['open_fds']:
        raise RuntimeError('Soak FD recovery mismatch')


async def load(peers, action, seconds, cap, profile='legacy'):
    deadline = time.monotonic() + seconds
    async def worker(peer, user):
        latencies = []
        for number in range(cap):
            if time.monotonic() >= deadline:
                break
            start = time.perf_counter()
            if action == 'dispatcher-error':
                await correlated_error(peer, profile)
            else:
                reply = await peer.request(action, {'number': number})
                if reply != {'status': 'ok', 'calls': 1, 'number': number, 'userId': user}:
                    raise RuntimeError('Unexpected counter reply')
            latencies.append((time.perf_counter() - start) * 1000)
        return latencies
    start = time.monotonic()
    tasks = [asyncio.create_task(worker(p, i)) for i, p in enumerate(peers, 1)]
    try:
        groups = await asyncio.gather(*tasks)
    finally:
        for task in tasks:
            task.cancel()
        await asyncio.gather(*tasks, return_exceptions=True)
    elapsed = time.monotonic() - start
    values = [v for group in groups for v in group]
    return {'requests': len(values), 'elapsed_s': elapsed, 'requests_per_second': len(values) / elapsed,
            'latency_ms': stats(values), 'peers_at_request_cap': sum(len(group) == cap for group in groups)}


async def measure_load(peers, action, args, pid):
    """Record CPU work as well as wall throughput; /proc CPU is tick-granular."""
    host_before = list(os.getloadavg())
    client_before = time.process_time()
    before = sample(pid)
    metrics = await load(peers, action, args.seconds, args.max_requests_per_peer, args.extension_profile)
    after = sample(pid)
    client_cpu = time.process_time() - client_before
    count = metrics['requests']
    if count <= 0:
        raise RuntimeError('No requests completed during load')
    return metrics | phase(before, after) | {
        'load_elapsed_s': metrics['elapsed_s'],
        'server_cpu_us_per_request': (after['cpu_s'] - before['cpu_s']) * 1e6 / count,
        'client_cpu_us_per_request': client_cpu * 1e6 / count,
        'host_loadavg_before': host_before,
        'host_loadavg_after': list(os.getloadavg()),
    }


# Extra snapshots are only taken in soak mode, never in the short profiles.
def resource_snapshot(pid):
    return sample(pid) | {'open_fds': len(list(Path(f'/proc/{pid}/fd').iterdir()))}


async def checked_gather(*coroutines):
    tasks = [asyncio.create_task(c) for c in coroutines]
    try:
        return await asyncio.gather(*tasks)
    finally:
        for task in tasks:
            task.cancel()
        await asyncio.gather(*tasks, return_exceptions=True)


async def diagnostics(peer, connections, probe_ms, joined, collect_gc=False):
    reply = await peer.request('channel', {'operation': 'diagnostics', 'collect_gc': collect_gc})
    diag = reply['diagnostics']
    expected = dict(running=True, stopping=False, connections=connections,
                    associated_connections=connections, users=connections,
                    tcp_connections=connections, upgraded_connections=connections,
                    awaiting_first_validation=0, channels=int(joined),
                    channel_memberships=connections if joined else 0,
                    timers=int(probe_ms > 0), actions=4)
    if diag != expected:
        raise RuntimeError(f'Unexpected live diagnostics: {diag!r}')
    if not all(isinstance(reply.get(k), int) and reply[k] >= 0
               for k in ('php_used_bytes', 'php_allocated_bytes')):
        raise RuntimeError('Invalid PHP memory snapshot')
    if not isinstance(reply.get('gc_enabled'), bool) or not isinstance(reply.get('gc_status'), dict):
        raise RuntimeError('Invalid GC snapshot')
    if collect_gc:
        if not all(type(reply.get(k)) is int and reply[k] >= 0 for k in (
                'gc_collected_cycles', 'php_used_after_gc_bytes', 'php_allocated_after_gc_bytes')):
            raise RuntimeError('Missing explicit GC measurement')
        if not isinstance(reply.get('gc_status_after'), dict):
            raise RuntimeError('Missing GC status after collection')
    elif 'gc_collected_cycles' in reply:
        raise RuntimeError('Unexpected explicit GC collection')
    return reply


async def soak(args, peers, port, pid):
    """Paced activity and churn on one child, with bounded memory samples."""
    cycles = []
    baseline = resource_snapshot(pid)
    sequence = 0
    for cycle in range(1, args.soak_cycles + 1):
        print(f'Soak cycle {cycle}/{args.soak_cycles}: opening {args.connections} peers', flush=True)
        before = resource_snapshot(pid)
        require_recovered_fds(baseline, before)
        for i in range(1, args.connections + 1):
            peer = await Peer.connect(port, args.comparison_input)
            peers.append(peer)
            if await peer.request('login', {'token': f'bench-{i}'}) != {'status': 'ok'}:
                raise RuntimeError('Soak login failed')
        # Before joining, no subscriptions from earlier cycles may remain.
        initial = await diagnostics(peers[0], len(peers), args.probe_ms, False)
        for peer in peers:
            if await peer.request('channel', {'operation': 'join'}) != {'status': 'ok'}:
                raise RuntimeError('Soak join failed')
        active_before = resource_snapshot(pid)
        joined = await diagnostics(peers[0], len(peers), args.probe_ms, True)
        # Exercise rejection and correlation after every reconnect, including a
        # bounded wide tree and late duplicate/syntax errors in strict profiles.
        contract_checks = 0
        if args.comparison_input:
            await check_input_contract(peers[0], args.extension_profile)
            contract_checks = 2
        if args.extension_profile in ('strict', 'combined'):
            contract_checks += await check_strict_soak_contract(peers[0], args.extension_profile)
        snapshots = []
        request_latencies, fanout_latencies = [], []
        deadline = time.monotonic() + args.soak_seconds

        async def action(peer, user, number):
            start = time.perf_counter()
            reply = await peer.request('private-counter', {'number': number})
            if reply != {'status': 'ok', 'calls': 1, 'number': number, 'userId': user}:
                raise RuntimeError('Unexpected soak counter reply')
            return (time.perf_counter() - start) * 1000

        while time.monotonic() < deadline:
            start_round = time.monotonic()
            sequence += 1
            request_latencies.extend(await checked_gather(*(action(p, i, sequence) for i, p in enumerate(peers, 1))))
            start = time.perf_counter()
            await peers[0].send('channel', {'operation': 'push', 'sequence': sequence})
            replies = await checked_gather(*(p.receive() for p in peers))
            if any(r != {'event': 'benchmark', 'sequence': sequence} for r in replies):
                raise RuntimeError('Unexpected soak fanout event')
            if await peers[0].receive() != {'status': 'ok', 'delivered': len(peers)}:
                raise RuntimeError('Unexpected soak fanout acknowledgment')
            fanout_latencies.append((time.perf_counter() - start) * 1000)
            snapshots.append(resource_snapshot(pid))
            await asyncio.sleep(max(0, min(deadline, start_round + args.soak_interval) - time.monotonic()))
        # Check all peers after the last idle stretch, not only the sender.
        sequence += 1
        request_latencies.extend(await checked_gather(*(action(p, i, sequence) for i, p in enumerate(peers, 1))))
        if args.comparison_input:
            await checked_gather(*(correlated_error(p, args.extension_profile) for p in peers))
        final = await diagnostics(peers[0], len(peers), args.probe_ms, True, collect_gc=args.soak_gc)
        active_after = resource_snapshot(pid)
        pings = [p.ping_count for p in peers]
        if args.soak_seconds >= 65 and min(pings) < 1:
            raise RuntimeError('At least one peer did not receive a heartbeat during the soak')
        await checked_gather(*(p.close() for p in peers))
        peers.clear()
        recovery_before = resource_snapshot(pid)
        await asyncio.sleep(args.idle_seconds)
        recovery_after = resource_snapshot(pid)
        require_recovered_fds(baseline, recovery_after)
        cycles.append({'cycle': cycle, 'before_connect': before, 'initial_php': initial,
                       'joined_php': joined, 'final_php': final,
                       'connected': phase(active_before, active_after),
                       'samples': snapshots, 'active_after': active_after,
                       'requests': stats(request_latencies), 'fanout_ms': stats(fanout_latencies),
                       'notifications': len(fanout_latencies) * args.connections,
                       'input_contract_checks': contract_checks,
                       'dispatcher_error_replies': args.connections if args.comparison_input else 0,
                       'heartbeat_pings': {'min': min(pings), 'max': max(pings), 'total': sum(pings)},
                       'recovery': phase(recovery_before, recovery_after), 'after_recovery': recovery_after})
        print(f'Cycle {cycle}: recovery RSS {recovery_after["rss_bytes"] / 1048576:.2f} MiB, '
              f'FDs {recovery_after["open_fds"]} (initial {baseline["open_fds"]})', flush=True)
    return {'baseline': baseline, 'cycles': cycles}


async def run(args):
    peers = []
    result = {'schema': 1, 'utc': time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()),
              'platform': platform.platform(), 'python': platform.python_version(),
              'logical_cpus': os.cpu_count(), 'arguments': vars(args).copy(),
              'runner_sha256': hashlib.sha256(Path(__file__).read_bytes()).hexdigest()}
    result['arguments']['output'] = str(args.output)
    try:
        result['git_commit'] = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True, stderr=subprocess.DEVNULL).strip()
        result['git_dirty'] = bool(subprocess.check_output(['git', 'status', '--porcelain', '--untracked-files=no'], cwd=ROOT, text=True).strip())
    except (OSError, subprocess.SubprocessError):
        result['git_commit'] = None
    with tempfile.TemporaryDirectory(prefix='ofw-ws-bench-') as tmp:
        work = Path(tmp)
        with (work / 'process.log').open('w+b') as log:
            child = subprocess.Popen([args.php, str(ROOT / 'benchmarks/server.php'), tmp,
                                      str(max(1, args.connections)), str(args.probe_ms), args.extension_profile], stdout=log, stderr=log)
            try:
                deadline = time.monotonic() + TIMEOUT
                while True:
                    content = (work / 'process.log').read_text(errors='replace')
                    match = re.search(r'BENCH_READY Listening on: tcp://127\.0\.0\.1:(\d+)', content)
                    if match:
                        port = int(match[1])
                        break
                    if child.poll() is not None or time.monotonic() >= deadline:
                        raise RuntimeError('Benchmark server failed to start: ' + content[-2000:])
                    await asyncio.sleep(.02)
                print(f'Local benchmark: {args.connections} peers, PHP PID {child.pid}', flush=True)
                first = sample(child.pid)
                await asyncio.sleep(args.idle_seconds)
                result['idle_empty'] = phase(first, sample(child.pid))
                result['resources_empty'] = resource_snapshot(child.pid)
                if args.soak_cycles:
                    result['soak'] = await asyncio.wait_for(soak(args, peers, port, child.pid), 550 - args.idle_seconds)
                else:
                    handshakes, logins = [], []
                    for i in range(1, args.connections + 1):
                        start = time.perf_counter()
                        p = await Peer.connect(port, args.comparison_input)
                        peers.append(p)
                        handshakes.append((time.perf_counter() - start) * 1000)
                        start = time.perf_counter()
                        if await p.request('login', {'token': f'bench-{i}'}) != {'status': 'ok'}:
                            raise RuntimeError('Login failed')
                        logins.append((time.perf_counter() - start) * 1000)
                    result['handshake_ms'], result['login_ms'] = stats(handshakes), stats(logins)
                    if peers:
                        # Warm up one real OFW component per connection outside timed load.
                        for i, p in enumerate(peers, 1):
                            if await p.request('private-counter', {'number': -1}) != {'status': 'ok', 'calls': 1, 'number': -1, 'userId': i}:
                                raise RuntimeError('Warmup failed')
                        if args.comparison_input:
                            await check_input_contract(peers[0], args.extension_profile)
                        result['resources_connected'] = resource_snapshot(child.pid)
                        first = sample(child.pid)
                        await asyncio.sleep(args.idle_seconds)
                        result['idle_connected'] = phase(first, sample(child.pid))
                        for action in ('counter', 'private-counter'):
                            print(f'Measuring {action} ...', flush=True)
                            result[action] = await measure_load(peers, action, args, child.pid)
                        if args.comparison_input:
                            result['dispatcher-error'] = await measure_load(peers, 'dispatcher-error', args, child.pid)
                        for p in peers:
                            if await p.request('channel', {'operation': 'join'}) != {'status': 'ok'}:
                                raise RuntimeError('Channel join failed')
                        fanout = []
                        for seq in range(args.fanout_rounds):
                            start = time.perf_counter()
                            await peers[0].send('channel', {'operation': 'push', 'sequence': seq})
                            replies = await asyncio.gather(*(p.receive() for p in peers))
                            if any(r != {'event': 'benchmark', 'sequence': seq} for r in replies):
                                raise RuntimeError('Unexpected fanout event')
                            if await peers[0].receive() != {'status': 'ok', 'delivered': len(peers)}:
                                raise RuntimeError('Unexpected fanout acknowledgment')
                            fanout.append((time.perf_counter() - start) * 1000)
                        result['channel_fanout_ms'] = stats(fanout)
                        result['channel_recipients_per_round'] = len(peers)
                        result['resources_after_load'] = resource_snapshot(child.pid)
                    result['rss_before_disconnect_bytes'] = sample(child.pid)['rss_bytes']
                    await asyncio.gather(*(p.close() for p in peers))
                    peers.clear()
                    first = sample(child.pid)
                    await asyncio.sleep(args.idle_seconds)
                    result['recovery'] = phase(first, sample(child.pid))
                    result['resources_recovered'] = resource_snapshot(child.pid)
                child.terminate()
                await asyncio.to_thread(child.wait, TIMEOUT)
                if child.returncode != 0:
                    raise RuntimeError('Server shutdown failed: ' + (work / 'process.log').read_text(errors='replace')[-2000:])
                server = json.loads((work / 'server-report.json').read_text())
                if server['extension_profile'] != args.extension_profile:
                    raise RuntimeError('Unexpected server extension profile')
                server['loop_lag_ms'] = stats(server['loop_lag_ms'])
                diag = server['diagnostics_after_stop']
                if server['plugin_errors'] or diag['running'] or diag['stopping'] or any(diag[k] for k in (
                        'connections', 'associated_connections', 'users', 'timers', 'tcp_connections',
                        'upgraded_connections', 'awaiting_first_validation', 'channels', 'channel_memberships')):
                    raise RuntimeError('Server reported errors or leaked state')
                result['server'] = server
            finally:
                await asyncio.gather(*(p.close() for p in peers), return_exceptions=True)
                if child.poll() is None:
                    child.terminate()
                    try:
                        await asyncio.to_thread(child.wait, 3)
                    except subprocess.TimeoutExpired:
                        child.kill()
                        await asyncio.to_thread(child.wait)
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', default='php', help='PHP CLI binary (must have pcntl)')
    parser.add_argument('--connections', type=int, default=10)
    parser.add_argument('--seconds', type=float, default=5, help='Maximum duration per request phase')
    parser.add_argument('--idle-seconds', type=float, default=5)
    parser.add_argument('--max-requests-per-peer', type=int, default=1000)
    parser.add_argument('--fanout-rounds', type=int, default=10)
    parser.add_argument('--probe-ms', type=int, default=100, help='Loop timing probe; 0 disables it')
    parser.add_argument('--soak-cycles', type=int, default=0, help='Repeat paced connect/use/disconnect cycles on one PHP process')
    parser.add_argument('--soak-seconds', type=float, default=75, help='Connected duration per soak cycle')
    parser.add_argument('--soak-interval', type=float, default=5, help='Minimum interval between paced action/fanout rounds')
    parser.add_argument('--soak-gc', action='store_true', help='Explicitly collect PHP cycles in the final connected snapshot of each soak cycle (diagnostic experiment)')
    parser.add_argument('--extension-profile', choices=('legacy', 'correlation', 'strict', 'detailed', 'combined'),
                        default='legacy', help='Opt-in server features (combined enables all four improvements)')
    parser.add_argument('--comparison-input', action='store_true',
                        help='Add request IDs to identical traffic and exercise dispatcher errors')
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    if args.extension_profile != 'legacy':
        args.comparison_input = True
    if platform.system() != 'Linux' or not Path('/proc/self/stat').exists():
        parser.error('Linux with /proc required')
    if not (0 <= args.connections <= 500 and 0.1 <= args.seconds <= 60 and 0.1 <= args.idle_seconds <= 60
            and 1 <= args.max_requests_per_peer <= 40000
            and args.connections * args.max_requests_per_peer <= 1000000 and 1 <= args.fanout_rounds <= 100
            and (args.probe_ms == 0 or 10 <= args.probe_ms <= 1000)):
        parser.error('Arguments outside documented bounds')
    if not (0 <= args.soak_cycles <= 20 and 0.1 <= args.soak_seconds <= 240 and 0.1 <= args.soak_interval <= 60):
        parser.error('Invalid soak parameters')
    if args.soak_gc and not args.soak_cycles:
        parser.error('--soak-gc requires --soak-cycles')
    if args.soak_cycles and (not args.connections or
            args.idle_seconds + args.soak_cycles * (args.soak_seconds + args.idle_seconds) > 480):
        parser.error('Soak requires peers and nominal duration <= 480 seconds (600 s server watchdog)')
    if args.output.exists():
        parser.error('Output already exists; choose a fresh path')
    result = asyncio.run(run(args))
    args.output.parent.mkdir(parents=True, exist_ok=True)
    with args.output.open('x') as out:
        json.dump(result, out, indent=2, allow_nan=False)
        out.write('\n')
    print(f'Result: {args.output}')


if __name__ == '__main__':
    main()
