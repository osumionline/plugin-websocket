<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use InvalidArgumentException;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketHandler;
use Osumi\OsumiFramework\Plugins\OWebsocketHeartbeat;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleEvent as Event;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleNotification as Notification;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\HeartbeatLoop;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\MemoryConnection;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use RuntimeException;

/** Deterministic heartbeat timing and lifecycle regression tests. */
final class OWebsocketHeartbeatTest extends WebsocketTestCase {
    /**
     * Settings default to independent positive intervals; zero disables ping.
     * @return void
     */
    public function testHeartbeatSettings(): void {
        self::assertSame(['interval' => 30.0, 'timeout' => 60.0], OWebsocketHeartbeat::settings([]));
        self::assertSame(['interval' => 0.0, 'timeout' => 0.25], OWebsocketHeartbeat::settings([
            'heartbeat_interval' => 0, 'heartbeat_timeout' => '0.25'
        ]));
        self::assertSame(['interval' => 10.5, 'timeout' => 1.0], OWebsocketHeartbeat::settings([
            'heartbeat_interval' => 10.5, 'heartbeat_timeout' => 1
        ]));
    }

    /**
     * Reject invalid intervals instead of silently disabling heartbeat.
     * @return void
     */
    public function testInvalidHeartbeatSettings(): void {
        foreach (['heartbeat_interval', 'heartbeat_timeout'] as $key) {
            foreach ([null, false, [], '', 'invalid', -1, INF, NAN, '1e1000'] as $value) {
                try {
                    OWebsocketHeartbeat::settings([$key => $value]);
                    self::fail('Invalid heartbeat setting accepted.');
                } catch (InvalidArgumentException $e) {
                    self::assertStringContainsString($key, $e->getMessage());
                }
            }
        }
        $this->expectException(InvalidArgumentException::class);
        OWebsocketHeartbeat::settings(['heartbeat_timeout' => 0]);
    }

    /**
     * Disabled, idle and stale sockets do not create timers; duplicate opens are harmless.
     * @return void
     */
    public function testIdleAndDisabledHeartbeatOwnNoTimers(): void {
        $loop = new HeartbeatLoop();
        $heartbeat = new OWebsocketHeartbeat($loop, 2, 5);
        $disabled = new OWebsocketHeartbeat($loop, 0, 5);
        $socket = $this->connect(1);
        $disabled->track($socket);
        $heartbeat->track(new MemoryConnection(1));
        self::assertSame([], $loop->pending());
        $heartbeat->track($socket);
        $heartbeat->track($socket);
        self::assertCount(1, $loop->pending());
        $heartbeat->forget($socket);
        $loop->advance(100);
        self::assertSame([], $socket->messages);
        self::assertSame([], $loop->pending());
    }

    /**
     * Matching pong starts a fresh interval. Old and unsolicited pongs never extend a deadline.
     * @return void
     */
    public function testMatchingPongSchedulesNextPingWithoutOverlap(): void {
        $loop = new HeartbeatLoop();
        $heartbeat = new OWebsocketHeartbeat($loop, 2, 5);
        $socket = $this->connect(1);
        $heartbeat->track($socket);
        $heartbeat->pong($socket, 'unsolicited');
        $loop->advance(1);
        self::assertSame([], $socket->messages);
        $loop->advance(1);
        self::assertCount(1, $socket->messages);
        $first = $socket->messages[0];
        $loop->advance(3); // More than one ping interval, but still awaiting pong.
        self::assertCount(1, $socket->messages);
        $heartbeat->pong($socket, $first);
        $heartbeat->pong($socket, $first);
        $loop->advance(1);
        self::assertCount(1, $socket->messages);
        $loop->advance(1);
        self::assertCount(2, $socket->messages);
        self::assertNotSame($first, $socket->messages[1]);
        $heartbeat->pong($socket, $first);
        $loop->advance(5);
        self::assertSame(1, $socket->closeCalls);
        self::assertSame([], $loop->pending());
        self::assertNull(OWebsocket::getCurrentConnectionId());
    }

    /**
     * A missed pong retires only that socket, not a responsive session of the same user.
     * @return void
     */
    public function testTimeoutIsConnectionLocalAndNotARevocation(): void {
        $loop = new HeartbeatLoop();
        $heartbeat = new OWebsocketHeartbeat($loop, 2, 5);
        $first = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-a');
        $second = $this->connect(2);
        OWebsocket::setUserData(7, 'fixture-b');
        OWebsocket::setCurrentConnectionId(null);
        $validations = 0;
        OWebsocket::setValidateMethod(static function () use (&$validations): array {
            $validations++;
            return ['id' => 7];
        });
        $events = [];
        foreach (Event::cases() as $type) {
            OWebsocket::on($type, static function (Notification $event) use (&$events): void {
                $events[] = [$event->event, $event->connection_id, $event->user_id, $event->user_connection_count, $event->reason, OWebsocket::getCurrentConnectionId()];
            });
        }
        $heartbeat->track($first);
        $heartbeat->track($second);
        $loop->advance(2);
        self::assertNotSame($first->messages[0], $second->messages[0]);
        // A pong from the other socket cannot satisfy the first socket's deadline.
        $heartbeat->pong($first, $second->messages[0]);
        $heartbeat->pong($second, $second->messages[0]);
        $loop->advance(2);
        $heartbeat->pong($second, $second->messages[1]);
        $loop->advance(3);
        self::assertSame(1, $first->closeCalls);
        self::assertSame(0, $second->closeCalls);
        self::assertFalse(OWebsocket::isRegisteredConnection($first));
        self::assertTrue(OWebsocket::isRegisteredConnection($second));
        self::assertSame(0, $validations);
        self::assertSame([
            [Event::UserDisassociated, 1, 7, 1, 'heartbeat_timeout', null],
            [Event::ConnectionClosed, 1, 7, 1, 'heartbeat_timeout', null],
        ], $events);
        self::assertCount(1, $loop->pending());
        $heartbeat->stop();
    }

    /**
     * Normal close and transport error cancel timers, and stop preserves unrelated work.
     * @return void
     */
    public function testHeartbeatCleanupPreservesExternalTimers(): void {
        $loop = new HeartbeatLoop();
        $heartbeat = new OWebsocketHeartbeat($loop, 2, 5);
        $handler = new OWebsocketHandler($heartbeat);
        $first = new MemoryConnection(1);
        $second = new MemoryConnection(2);
        $third = new MemoryConnection(3);
        $handler->onOpen($first);
        $handler->onOpen($second);
        $handler->onOpen($third);
        $external = 0;
        $loop->addTimer(20, static function () use (&$external): void { $external++; });
        $handler->onClose($first);
        $loop->advance(2);
        $handler->onError($second, new RuntimeException('fixture'));
        self::assertCount(2, $loop->pending());
        $heartbeat->stop();
        $heartbeat->stop();
        $heartbeat->track($third);
        self::assertCount(1, $loop->pending());
        $loop->advance(100);
        self::assertSame(1, $external);
        self::assertSame([], $first->messages);
        self::assertCount(1, $second->messages);
        self::assertCount(1, $third->messages);
        self::assertSame(0, $third->closeCalls);
        self::assertSame([], $loop->pending());
    }

    /**
     * A queued callback and late pong belonging to a replaced socket cannot affect its replacement.
     * @return void
     */
    public function testStaleHeartbeatCannotAffectReusedIdentifier(): void {
        $loop = new HeartbeatLoop();
        $heartbeat = new OWebsocketHeartbeat($loop, 2, 5);
        $handler = new OWebsocketHandler($heartbeat);
        $old = new MemoryConnection(1);
        $handler->onOpen($old);
        $loop->advance(2);
        $deadline = $loop->pending()[0];
        $handler->onClose($old);
        $new = new MemoryConnection(1);
        $handler->onOpen($new);
        ($deadline->getCallback())($deadline);
        $heartbeat->pong($old, $old->messages[0]);
        self::assertTrue(OWebsocket::isRegisteredConnection($new));
        self::assertSame(0, $new->closeCalls);
        self::assertCount(1, $loop->pending());
        $loop->advance(2);
        self::assertCount(1, $new->messages);
        $heartbeat->stop();
    }

    /**
     * A failed ping transport is isolated and does not prevent another peer's ping.
     * @return void
     */
    public function testPingSendFailureIsIsolated(): void {
        $loop = new HeartbeatLoop();
        $heartbeat = new OWebsocketHeartbeat($loop, 2, 5);
        $first = $this->connect(1);
        $second = $this->connect(2);
        $first->onSend = static function (): void { throw new RuntimeException('fixture private payload'); };
        OWebsocket::setLogger(null); // Exercise the real default sink in an isolated file.
        $log = tempnam(sys_get_temp_dir(), 'ws-heartbeat-');
        self::assertIsString($log);
        $previousLog = ini_get('error_log');
        ini_set('error_log', $log);
        try {
            $heartbeat->track($first);
            $heartbeat->track($second);
            $loop->advance(2);
            self::assertSame(1, $first->closeCalls);
            self::assertFalse(OWebsocket::isRegisteredConnection($first));
            self::assertCount(1, $second->messages);
            self::assertCount(1, $loop->pending());
            $contents = (string) file_get_contents($log);
            self::assertStringContainsString('Heartbeat transport or timer failed.', $contents);
            self::assertStringNotContainsString('fixture private payload', $contents);
        } finally {
            $heartbeat->stop();
            ini_set('error_log', (string) $previousLog);
            unlink($log);
        }
    }
}
