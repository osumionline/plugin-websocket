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
    def __init__(self, reader, writer):
        self.reader, self.writer = reader, writer
        self.queue = asyncio.Queue(maxsize=8)
        self.task = asyncio.create_task(self.read())

    @classmethod
    async def connect(cls, port):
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
            return cls(reader, writer)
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
        self.writer.write(frame(1, json.dumps({'action': action, 'data': data}, separators=(',', ':')).encode()))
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


async def load(peers, action, seconds, cap):
    deadline = time.monotonic() + seconds
    async def worker(peer, user):
        latencies = []
        for number in range(cap):
            if time.monotonic() >= deadline:
                break
            start = time.perf_counter()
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
            'latency_ms': stats(values)}


async def run(args):
    peers = []
    result = {'schema': 1, 'utc': time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()),
              'platform': platform.platform(), 'python': platform.python_version(),
              'logical_cpus': os.cpu_count(), 'arguments': vars(args).copy()}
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
                                      str(max(1, args.connections)), str(args.probe_ms)], stdout=log, stderr=log)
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
                handshakes, logins = [], []
                for i in range(1, args.connections + 1):
                    start = time.perf_counter()
                    p = await Peer.connect(port)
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
                    first = sample(child.pid)
                    await asyncio.sleep(args.idle_seconds)
                    result['idle_connected'] = phase(first, sample(child.pid))
                    for action in ('counter', 'private-counter'):
                        print(f'Measuring {action} ...', flush=True)
                        first = sample(child.pid)
                        metrics = await load(peers, action, args.seconds, args.max_requests_per_peer)
                        result[action] = metrics | phase(first, sample(child.pid))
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
                result['rss_before_disconnect_bytes'] = sample(child.pid)['rss_bytes']
                await asyncio.gather(*(p.close() for p in peers))
                peers.clear()
                first = sample(child.pid)
                await asyncio.sleep(args.idle_seconds)
                result['recovery'] = phase(first, sample(child.pid))
                child.terminate()
                await asyncio.to_thread(child.wait, TIMEOUT)
                if child.returncode != 0:
                    raise RuntimeError('Server shutdown failed: ' + (work / 'process.log').read_text(errors='replace')[-2000:])
                server = json.loads((work / 'server-report.json').read_text())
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
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    if platform.system() != 'Linux' or not Path('/proc/self/stat').exists():
        parser.error('Linux with /proc required')
    if not (0 <= args.connections <= 500 and 0.1 <= args.seconds <= 60 and 0.1 <= args.idle_seconds <= 60
            and 1 <= args.max_requests_per_peer <= 2000 and 1 <= args.fanout_rounds <= 100
            and (args.probe_ms == 0 or 10 <= args.probe_ms <= 1000)):
        parser.error('Arguments outside documented bounds')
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
