<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use InvalidArgumentException;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAdmission;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleEvent as Event;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleNotification as Notification;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\HeartbeatLoop;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\MemoryConnection;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use React\Socket\ConnectionInterface as TcpConnection;

/** Deterministic regression tests for admission quotas and one-shot deadlines. */
final class OWebsocketAdmissionTest extends WebsocketTestCase {
    /**
     * Create a TCP double that emits close synchronously and exactly once.
     * @param int $closes Counter of requested transport closes.
     * @return TcpConnection In-memory transport stub.
     */
    private function peer(int &$closes): TcpConnection {
        $listeners = [];
        $closed = false;
        $peer = $this->createStub(TcpConnection::class);
        $peer->method('on')->willReturnCallback(static function ($event, $listener) use (&$listeners): void {
            $listeners[$event][] = $listener;
        });
        $peer->method('close')->willReturnCallback(static function () use (&$closes, &$closed, &$listeners): void {
            $closes++;
            if (!$closed) {
                $closed = true;
                foreach ($listeners['close'] ?? [] as $listener) {
                    $listener();
                }
            }
        });
        return $peer;
    }

    /**
     * Reserve a TCP slot and bind its distinct Ratchet HTTP decorator.
     * @param OWebsocketAdmission $guard Admission registry.
     * @param TcpConnection $peer TCP transport.
     * @param int $id Resource identifier.
     * @return MemoryConnection HTTP decorator double.
     */
    private function bind(OWebsocketAdmission $guard, TcpConnection $peer, int $id): MemoryConnection {
        self::assertTrue($guard->accept($peer));
        $raw = new MemoryConnection($id);
        $guard->bind($peer, $raw);
        return $raw;
    }

    /**
     * Complete a tracked upgrade, with a WebSocket close linked to its TCP peer.
     * @param OWebsocketAdmission $guard Admission registry.
     * @param TcpConnection $peer TCP transport.
     * @param MemoryConnection $raw HTTP decorator.
     * @return MemoryConnection Registered WebSocket double.
     */
    private function upgrade(OWebsocketAdmission $guard, TcpConnection $peer, MemoryConnection $raw): MemoryConnection {
        self::assertTrue($guard->allowsUpgrade($raw));
        $ws = $this->connect($raw->resourceId);
        $ws->onClose = static function () use ($peer): void { $peer->close(); };
        self::assertTrue($guard->upgraded($ws));
        return $ws;
    }

    /**
     * Defaults are finite, and zero explicitly disables individual controls.
     * @return void
     */
    public function testSettings(): void {
        self::assertSame(['max_tcp_connections' => 512, 'max_connections' => 256,
            'max_unauthenticated_connections' => 32, 'handshake_timeout' => 10.0,
            'authentication_timeout' => 30.0], OWebsocketAdmission::settings([]));
        self::assertSame(0, OWebsocketAdmission::settings(['max_connections' => 0])['max_connections']);
        self::assertSame(0.0, OWebsocketAdmission::settings(['handshake_timeout' => 0])['handshake_timeout']);
        self::assertSame(0.25, OWebsocketAdmission::settings(['authentication_timeout' => 0.25])['authentication_timeout']);
    }

    /**
     * Invalid, ambiguous and non-finite configuration must fail at startup.
     * @return void
     */
    public function testInvalidSettings(): void {
        foreach ([['max_connections' => -1], ['max_tcp_connections' => '5'],
            ['max_unauthenticated_connections' => 1.5], ['max_connections' => null],
            ['max_connections' => true], ['handshake_timeout' => -0.5],
            ['authentication_timeout' => INF], ['authentication_timeout' => NAN],
            ['handshake_timeout' => '0.5']] as $config) {
            $rejected = false;
            try {
                OWebsocketAdmission::settings($config);
            } catch (InvalidArgumentException) {
                $rejected = true;
            }
            self::assertTrue($rejected);
        }
    }

    /**
     * Incomplete handshakes consume TCP capacity and release it on deadline.
     * @return void
     */
    public function testTcpLimitAndHandshakeDeadline(): void {
        $loop = new HeartbeatLoop();
        $guard = new OWebsocketAdmission($loop, ['max_tcp_connections' => 1, 'handshake_timeout' => 2]);
        self::assertSame([], $loop->pending());
        $a = $b = 0;
        $first = $this->peer($a);
        $second = $this->peer($b);
        $this->bind($guard, $first, 1);
        self::assertFalse($guard->accept($second));
        $loop->advance(1.0);
        self::assertSame(0, $a);
        $loop->advance(1.0);
        self::assertSame(1, $a);
        self::assertSame([], $loop->pending());
        $this->bind($guard, $second, 2);
        $second->close();
        self::assertSame([], $loop->pending());
    }

    /**
     * Initial successful validation releases anonymous quota but not total quota.
     * @return void
     */
    public function testUpgradeAndAnonymousQuotasAreIndependent(): void {
        $loop = new HeartbeatLoop();
        $guard = new OWebsocketAdmission($loop, ['max_connections' => 2, 'max_unauthenticated_connections' => 1]);
        $a = $b = $c = 0;
        $first = $this->peer($a);
        $second = $this->peer($b);
        $third = $this->peer($c);
        $ws = $this->upgrade($guard, $first, $this->bind($guard, $first, 1));
        $raw2 = $this->bind($guard, $second, 2);
        self::assertFalse($guard->allowsUpgrade($raw2));
        self::assertSame(['tcp_connections' => 2, 'upgraded_connections' => 1, 'awaiting_first_validation' => 1], $guard->getCounts());
        $guard->validated($ws);
        $guard->validated($ws);
        self::assertSame(['tcp_connections' => 2, 'upgraded_connections' => 1, 'awaiting_first_validation' => 0], $guard->getCounts());
        $ws2 = $this->upgrade($guard, $second, $raw2);
        $guard->validated($ws2);
        $raw3 = $this->bind($guard, $third, 3);
        self::assertFalse($guard->allowsUpgrade($raw3));
        $first->close();
        self::assertTrue($guard->allowsUpgrade($raw3));
        $second->close();
        $third->close();
        self::assertSame(['tcp_connections' => 0, 'upgraded_connections' => 0, 'awaiting_first_validation' => 0], $guard->getCounts());
        self::assertSame([], $loop->pending());
    }

    /**
     * An initial authentication timeout retires just the exact socket, without revoking a user.
     * @return void
     */
    public function testAuthenticationDeadlineIsConnectionLocal(): void {
        $loop = new HeartbeatLoop();
        $guard = new OWebsocketAdmission($loop, ['handshake_timeout' => 1, 'authentication_timeout' => 3]);
        $a = $b = 0;
        $first = $this->peer($a);
        $second = $this->peer($b);
        $ws = $this->upgrade($guard, $first, $this->bind($guard, $first, 1));
        OWebsocket::setUserData(7, 'unvalidated');
        $ws2 = $this->upgrade($guard, $second, $this->bind($guard, $second, 2));
        OWebsocket::setUserData(7, 'valid');
        $guard->validated($ws2);
        $events = [];
        foreach ([Event::ConnectionClosed, Event::UserDisassociated, Event::UserRevoked] as $type) {
            OWebsocket::on($type, static function (Notification $event) use (&$events): void {
                $events[] = [$event->event, $event->reason, $event->user_connection_count];
            });
        }
        $loop->advance(3.0);
        self::assertFalse(OWebsocket::isRegisteredConnection($ws));
        self::assertTrue(OWebsocket::isRegisteredConnection($ws2));
        self::assertSame(1, $a);
        self::assertSame(0, $b);
        self::assertSame([[Event::UserDisassociated, 'authentication_timeout', 1],
            [Event::ConnectionClosed, 'authentication_timeout', 1]], $events);
        self::assertSame([], $loop->pending());
        $second->close();
    }

    /**
     * Cancelled deadlines cannot affect a replacement resource ID; stop owns only its timers.
     * @return void
     */
    public function testStaleDeadlineAndStopPreserveOtherTimers(): void {
        $loop = new HeartbeatLoop();
        $guard = new OWebsocketAdmission($loop);
        $a = $b = 0;
        $first = $this->peer($a);
        $this->bind($guard, $first, 1);
        $old = $loop->pending()[0];
        $first->close();
        $second = $this->peer($b);
        $raw = $this->bind($guard, $second, 1);
        ($old->getCallback())($old);
        self::assertSame(0, $b);
        self::assertTrue($guard->allowsUpgrade($raw));
        $external = $loop->addTimer(60, static function (): void {});
        $guard->stop();
        self::assertSame([$external], $loop->pending());
        self::assertFalse($guard->allowsUpgrade($raw));
        $second->close();
        $loop->cancelTimer($external);
    }

    /**
     * Disabled deadlines create no timers even for anonymous and incomplete peers.
     * @return void
     */
    public function testDisabledDeadlinesCreateNoTimers(): void {
        $loop = new HeartbeatLoop();
        $guard = new OWebsocketAdmission($loop, ['handshake_timeout' => 0, 'authentication_timeout' => 0]);
        $a = 0;
        $first = $this->peer($a);
        $this->upgrade($guard, $first, $this->bind($guard, $first, 1));
        self::assertSame([], $loop->pending());
        $loop->advance(300);
        self::assertSame(0, $a);
        $first->close();
    }

    /**
     * A rejected upgraded transport retains its slot until the grace deadline closes it.
     * @return void
     */
    public function testRejectedSocketGraceReleasesPhysicalQuota(): void {
        $loop = new HeartbeatLoop();
        $guard = new OWebsocketAdmission($loop, ['max_tcp_connections' => 1]);
        $a = $b = 0;
        $first = $this->peer($a);
        $second = $this->peer($b);
        $ws = $this->upgrade($guard, $first, $this->bind($guard, $first, 1));
        $guard->validated($ws);
        $guard->closeAfterGrace($ws);
        self::assertFalse($guard->accept($second));
        $loop->advance(0.5);
        self::assertSame(0, $a);
        $loop->advance(0.5);
        self::assertSame(1, $a);
        self::assertSame([], $loop->pending());
        self::assertTrue($guard->accept($second));
        $second->close();
    }

}
