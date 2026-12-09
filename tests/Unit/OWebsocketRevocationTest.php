<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\OWebsocketHandler;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleEvent as Event;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleNotification as Notification;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\MemoryConnection;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\LifecycleProbeComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use RuntimeException;

/** Regression coverage of explicit local connection and credential eviction. */
final class OWebsocketRevocationTest extends WebsocketTestCase {
    /**
     * Register a socket and its synthetic association.
     * @param int $connection_id Socket identifier.
     * @param int|string $user_id User identifier.
     * @param string $token Fixture credential.
     * @return MemoryConnection Registered socket.
     */
    private function session(int $connection_id, int|string $user_id, string $token): MemoryConnection {
        $socket = $this->connect($connection_id);
        OWebsocket::setUserData($user_id, $token);
        return $socket;
    }

    /**
     * Collect credential-free snapshots from every event type.
     * @param array $events Destination list of notifications.
     * @return void
     */
    private function record(array &$events): void {
        foreach (Event::cases() as $type) {
            OWebsocket::on($type, static function (Notification $event) use (&$events): void {
                $events[] = [$event->event->value, $event->connection_id, $event->user_id,
                    $event->user_connection_count, $event->reason, OWebsocket::getCurrentConnectionId()];
            });
        }
    }

    /**
     * An explicit socket revocation affects neither its sibling nor current context.
     * @return void
     */
    public function testRevokeSingleConnectionPreservesSibling(): void {
        OWebsocket::setValidateMethod(static fn (string $token): ?array => $token === 'shared' ? ['id' => 7] : null);
        $first = $this->session(1, 7, 'shared');
        $second = $this->session(2, 7, 'shared');
        $events = [];
        $this->record($events);
        self::assertTrue(OWebsocket::revokeConnection('1'));
        self::assertFalse(OWebsocket::revokeConnection(1));
        self::assertSame(2, OWebsocket::getCurrentConnectionId());
        self::assertSame('shared', OWebsocket::getUserData()['token']);
        OWebsocket::sendToUser(7, '{}');
        self::assertSame([], $first->messages);
        self::assertSame(['{}'], $second->messages);
        self::assertSame([1, 0], [$first->closeCalls, $second->closeCalls]);
        self::assertSame([
            ['user_disassociated', 1, 7, 1, 'connection_revoked', null],
            ['connection_closed', 1, 7, 1, 'connection_revoked', null],
        ], $events);
    }

    /**
     * Anonymous sockets can be revoked, and the current context is cleared.
     * @return void
     */
    public function testRevokeCurrentAnonymousConnection(): void {
        $socket = $this->connect(1);
        $events = [];
        $this->record($events);
        self::assertTrue(OWebsocket::revokeConnection(1));
        self::assertNull(OWebsocket::getCurrentConnectionId());
        OWebsocket::send('{}');
        self::assertSame([], $socket->messages);
        self::assertSame(1, $socket->closeCalls);
        self::assertSame([['connection_closed', 1, null, null, 'connection_revoked', null]], $events);
    }

    /**
     * Exact credential matching is scoped to the canonical user identifier.
     * @return void
     */
    public function testSessionRevocationIsExactAndUserScoped(): void {
        OWebsocket::setValidateMethod(static fn (string $token): ?array => $token === 'Secret-token' ? ['id' => 7] : null);
        $first = $this->session(1, 7, 'secret-token');
        $same = $this->session(2, '7', 'secret-token');
        $different = $this->session(3, 7, 'Secret-token');
        $other = $this->session(4, 8, 'secret-token');
        $events = [];
        $this->record($events);
        self::assertSame(2, OWebsocket::revokeSession('7', 'secret-token'));
        self::assertSame(0, OWebsocket::revokeSession(7, 'secret-token'));
        self::assertSame([1, 1, 0, 0], [$first->closeCalls, $same->closeCalls, $different->closeCalls, $other->closeCalls]);
        self::assertSame(4, OWebsocket::getCurrentConnectionId());
        self::assertSame([
            ['user_disassociated', 1, 7, 2, 'session_revoked', null],
            ['connection_closed', 1, 7, 2, 'session_revoked', null],
            ['user_disassociated', 2, 7, 1, 'session_revoked', null],
            ['connection_closed', 2, 7, 1, 'session_revoked', null],
            ['session_revoked', null, 7, 1, 'session_revoked', null],
        ], $events);
        self::assertStringNotContainsString('secret-token', json_encode($events, JSON_THROW_ON_ERROR));
        OWebsocket::sendToUser(7, '{}');
        self::assertSame(['{}'], $different->messages);
        self::assertSame([], $other->messages);
    }

    /**
     * Missing or blank credential selectors are no-ops, without invoking validation.
     * @return void
     */
    public function testMissingSelectorsDoNotValidateOrNotify(): void {
        $socket = $this->session(1, 7, '');
        $calls = 0;
        $events = [];
        $this->record($events);
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls): ?array {
            $calls++;
            return null;
        });
        self::assertSame(0, OWebsocket::revokeSession(7, ''));
        self::assertSame(0, OWebsocket::revokeSession(7, '   '));
        self::assertSame(0, OWebsocket::revokeSession(999, 'token'));
        self::assertSame(0, OWebsocket::revokeSession(7, 'missing'));
        self::assertSame(0, OWebsocket::revokeUser(999));
        self::assertFalse(OWebsocket::revokeConnection(999));
        self::assertSame(0, $calls);
        self::assertSame([], $events);
        self::assertSame(0, $socket->closeCalls);
        self::assertSame(1, OWebsocket::getCurrentConnectionId());
    }

    /**
     * The whole session batch is removed before callbacks, including reentrant closes.
     * @return void
     */
    public function testSessionBatchIsCommittedBeforeHooksAndClose(): void {
        OWebsocket::setValidateMethod(static fn (string $token): ?array => $token === 'other' ? ['id' => 7] : null);
        $first = $this->session(1, 7, 'token');
        $second = $this->session(2, 7, 'token');
        $remaining = $this->session(3, 7, 'other');
        $results = [];
        $handler = new OWebsocketHandler();
        OWebsocket::on(Event::UserDisassociated, static function (Notification $event) use (&$results): void {
            $results[] = OWebsocket::revokeSession(7, 'token');
            OWebsocket::sendToUser(7, '{}');
        });
        $first->onClose = static function () use ($handler, $first): void {
            $handler->onClose($first);
            throw new RuntimeException('fixture-close-failure');
        };
        $second->onClose = static function () use ($handler, $second): void {
            $handler->onError($second, new RuntimeException('fixture-error'));
        };
        self::assertSame(2, OWebsocket::revokeSession(7, 'token'));
        self::assertSame([0, 0], $results);
        self::assertSame([1, 1, 0], [$first->closeCalls, $second->closeCalls, $remaining->closeCalls]);
        self::assertSame([], $first->messages);
        self::assertSame([], $second->messages);
        self::assertSame(['{}', '{}'], $remaining->messages);
        self::assertSame(3, OWebsocket::getCurrentConnectionId());
    }

    /**
     * User-wide eviction emits one summary and preserves unrelated sockets.
     * @return void
     */
    public function testRevokeUserRemovesEverySession(): void {
        $first = $this->session(1, 7, 'a');
        $second = $this->session(2, 7, 'b');
        $other = $this->session(3, 8, 'a');
        $events = [];
        $this->record($events);
        self::assertSame(2, OWebsocket::revokeUser('7'));
        self::assertSame(0, OWebsocket::revokeUser(7));
        self::assertNull(OWebsocket::getUserData(7));
        self::assertNotNull(OWebsocket::getUserData(8));
        self::assertSame([1, 1, 0], [$first->closeCalls, $second->closeCalls, $other->closeCalls]);
        self::assertSame(['user_revoked', null, 7, 0, 'user_revoked', null], $events[array_key_last($events)]);
        self::assertCount(5, $events);
    }

    /**
     * A stale callback for a revoked socket cannot remove its replacement.
     * @return void
     */
    public function testDelayedCallbackCannotRevokeReplacement(): void {
        $old = $this->session(1, 7, 'a');
        self::assertTrue(OWebsocket::revokeConnection(1));
        $replacement = $this->session(1, 8, 'b');
        $handler = new OWebsocketHandler();
        $handler->onClose($old);
        $handler->onError($old, new RuntimeException('fixture-error'));
        self::assertSame(1, $old->closeCalls);
        self::assertSame(0, $replacement->closeCalls);
        self::assertSame(8, OWebsocket::getUserData()['id']);
        OWebsocket::send('{}');
        self::assertSame(['{}'], $replacement->messages);
    }

    /**
     * Revocation during validation cannot authorize the removed sender.
     * @return void
     */
    public function testRevocationDuringValidationAbortsProtectedAction(): void {
        $socket = $this->session(1, 7, 'a');
        $counts = [];
        OWebsocket::setValidateMethod(static function (string $token) use (&$counts): array {
            $counts[] = OWebsocket::revokeSession(7, $token);
            return ['id' => 7];
        });
        LifecycleProbeComponent::$calls = 0;
        OWebsocketAction::register('guarded', LifecycleProbeComponent::class, true);
        OWebsocket::handleMessage('{"action":"guarded","data":{}}');
        self::assertSame([1], $counts);
        self::assertSame(0, LifecycleProbeComponent::$calls);
        self::assertSame([], $socket->messages);
        self::assertSame(1, $socket->closeCalls);
        self::assertNull(OWebsocket::getCurrentConnectionId());
    }

    /**
     * The authoritative store must reject future logins; eviction is local only.
     * @return void
     */
    public function testRevocationDoesNotCreateAnImplicitBlacklist(): void {
        $valid = true;
        OWebsocket::setValidateMethod(static function (string $token) use (&$valid): ?array {
            return $valid && $token === 'a' ? ['id' => 7] : null;
        });
        $this->connect(1);
        self::assertTrue(OWebsocket::authenticate('a'));
        self::assertSame(1, OWebsocket::revokeSession(7, 'a'));
        $this->connect(2);
        self::assertTrue(OWebsocket::authenticate('a'));
        $valid = false;
        self::assertSame(1, OWebsocket::revokeSession(7, 'a'));
        $this->connect(3);
        self::assertFalse(OWebsocket::authenticate('a'));
        self::assertFalse(OWebsocket::hasUserData());
    }

    /**
     * The legacy facade continues selecting the current user when no ID is given.
     * @return void
     */
    public function testClearUserDataRetainsLegacyReasonAndImplicitUser(): void {
        $first = $this->session(1, 7, 'a');
        $second = $this->session(2, 7, 'b');
        $events = [];
        $this->record($events);
        OWebsocket::clearUserData();
        OWebsocket::clearUserData();
        self::assertSame([1, 1], [$first->closeCalls, $second->closeCalls]);
        self::assertSame(['user_revoked', null, 7, 0, 'user_clear', null], $events[array_key_last($events)]);
        self::assertCount(5, $events);
        self::assertNull(OWebsocket::getCurrentConnectionId());
    }
}
