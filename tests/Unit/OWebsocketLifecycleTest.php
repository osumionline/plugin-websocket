<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Error;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\OWebsocketHandler;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleEvent as Event;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleNotification as Notification;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\MemoryConnection;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\LifecycleProbeComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use RuntimeException;

/** Regression coverage of committed lifecycle transitions and listener isolation. */
final class OWebsocketLifecycleTest extends WebsocketTestCase {
    /**
     * Record every event type without assertions inside exception-isolated callbacks.
     * @param list<array> $events Recorded event tuples.
     * @return void
     */
    private function record(array &$events): void {
        foreach (Event::cases() as $type) {
            OWebsocket::on($type, static function (Notification $event) use (&$events): void {
                $events[] = [$event->event, $event->connection_id, $event->user_id,
                    $event->user_connection_count, $event->reason, OWebsocket::getCurrentConnectionId()];
            });
        }
    }

    /**
     * Physical connection opens are anonymous; duplicate and stale callbacks emit nothing.
     * @return void
     */
    public function testAnonymousOpenAndCloseAreIdempotent(): void {
        $events = [];
        $this->record($events);
        $handler = new OWebsocketHandler();
        $socket = new MemoryConnection(1);
        $handler->onOpen($socket);
        $handler->onOpen($socket);
        $handler->onClose($socket);
        $handler->onClose($socket);
        $handler->onError($socket, new RuntimeException('late error'));
        self::assertSame([
            [Event::ConnectionOpened, 1, null, null, 'open', null],
            [Event::ConnectionClosed, 1, null, null, 'transport_closed', null],
        ], $events);
        self::assertNull(OWebsocket::getCurrentConnectionId());
    }

    /**
     * Multiple tabs generate association counts, not repeated first/last transitions.
     * @return void
     */
    public function testMultipleConnectionsReportFirstAndLastAssociation(): void {
        $events = [];
        $this->record($events);
        $handler = new OWebsocketHandler();
        $first = $this->connect(1);
        OWebsocket::setUserData(7, 'secret-one');
        OWebsocket::setUserData('7', 'secret-refresh');
        $second = $this->connect(2);
        OWebsocket::setUserData(7, 'secret-two');
        $handler->onClose($first);
        self::assertNotNull(OWebsocket::getUserData(7));
        $handler->onClose($second);
        self::assertNull(OWebsocket::getUserData(7));
        self::assertSame([
            [Event::ConnectionOpened, 1, null, null, 'open', null],
            [Event::UserAssociated, 1, 7, 1, 'association', null],
            [Event::ConnectionOpened, 2, null, null, 'open', null],
            [Event::UserAssociated, 2, 7, 2, 'association', null],
            [Event::UserDisassociated, 1, 7, 1, 'transport_closed', null],
            [Event::ConnectionClosed, 1, 7, 1, 'transport_closed', null],
            [Event::UserDisassociated, 2, 7, 0, 'transport_closed', null],
            [Event::ConnectionClosed, 2, 7, 0, 'transport_closed', null],
        ], $events);
    }

    /**
     * A change of identity commits both indexes before notifying either listener.
     * @return void
     */
    public function testIdentityChangeEmitsCommittedTransitionsInOrder(): void {
        $this->connect(1);
        OWebsocket::setUserData(7, 'secret-old');
        $events = [];
        $this->record($events);
        $state = [];
        OWebsocket::on(Event::UserDisassociated, static function (Notification $event) use (&$state): void {
            $state = [OWebsocket::getUserData(7), OWebsocket::getUserData(8)['id'] ?? null];
        });
        OWebsocket::setUserData(8, 'secret-new');
        self::assertSame([null, 8], $state);
        self::assertSame([
            [Event::UserDisassociated, 1, 7, 0, 'identity_changed', null],
            [Event::UserAssociated, 1, 8, 1, 'identity_changed', null],
        ], $events);
        self::assertSame(1, OWebsocket::getCurrentConnectionId());
        self::assertSame(8, OWebsocket::getUserData()['id']);
    }

    /**
     * Error, disassociation and logical close are emitted exactly once, in order.
     * @return void
     */
    public function testTransportErrorNotifiesOnceDespiteReentrantClose(): void {
        $handler = new OWebsocketHandler();
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'secret-token');
        $events = [];
        $this->record($events);
        $socket->onClose = static function () use ($handler, $socket): void {
            $handler->onClose($socket);
            $handler->onError($socket, new RuntimeException('private-nested-error'));
        };
        $handler->onError($socket, new RuntimeException('private-error'));
        $handler->onError($socket, new RuntimeException('private-repeat'));
        self::assertSame([
            [Event::ConnectionError, 1, 7, 0, 'transport_error', null],
            [Event::UserDisassociated, 1, 7, 0, 'transport_error', null],
            [Event::ConnectionClosed, 1, 7, 0, 'transport_error', null],
        ], $events);
        self::assertSame(1, $socket->closeCalls);
        self::assertNull(OWebsocket::getUserData(7));
    }

    /**
     * A user-wide clear removes all registrations before the first event and
     * continues closing transports even when a close fails.
     * @return void
     */
    public function testUserClearCommitsBatchAndNotifiesRevocationOnce(): void {
        $first = $this->connect(1);
        OWebsocket::setUserData(7, 'secret-one');
        $second = $this->connect(2);
        OWebsocket::setUserData(7, 'secret-two');
        $other = $this->connect(3);
        OWebsocket::setUserData(8, 'other-secret');
        $events = [];
        $this->record($events);
        $observed = [];
        OWebsocket::on(Event::UserDisassociated, static function (Notification $event) use (&$observed): void {
            $observed[] = OWebsocket::getUserData(7);
            OWebsocket::sendToUser(7, '{}');
            OWebsocket::clearUserData(7);
        });
        $first->onClose = static function (): void {
            throw new RuntimeException('private-close-error');
        };
        OWebsocket::clearUserData('7');
        OWebsocket::clearUserData(7);
        self::assertSame([null, null], $observed);
        self::assertSame([
            [Event::UserDisassociated, 1, 7, 1, 'user_clear', null],
            [Event::ConnectionClosed, 1, 7, 1, 'user_clear', null],
            [Event::UserDisassociated, 2, 7, 0, 'user_clear', null],
            [Event::ConnectionClosed, 2, 7, 0, 'user_clear', null],
            [Event::UserRevoked, null, 7, 0, 'user_clear', null],
        ], $events);
        self::assertSame([1, 1, 0], [$first->closeCalls, $second->closeCalls, $other->closeCalls]);
        self::assertSame([], $first->messages);
        self::assertSame([], $second->messages);
        self::assertSame(3, OWebsocket::getCurrentConnectionId());
    }

    /**
     * Listener registration order, removal during delivery, and new registration
     * eligibility on the following event are deterministic.
     * @return void
     */
    public function testListenerRegistrationAndCancellationDuringDelivery(): void {
        $order = [];
        $second = 0;
        $first = OWebsocket::on(Event::ConnectionOpened, static function (Notification $event) use (&$order, &$second): void {
            $order[] = 'first';
            OWebsocket::off($second);
            OWebsocket::on(Event::ConnectionOpened, static function (Notification $event) use (&$order): void {
                $order[] = 'new';
            });
        });
        $second = OWebsocket::on(Event::ConnectionOpened, static function (Notification $event) use (&$order): void {
            $order[] = 'removed';
        });
        OWebsocket::on(Event::ConnectionOpened, static function (Notification $event) use (&$order): void {
            $order[] = 'third';
        });
        $this->connect(1);
        self::assertSame(['first', 'third'], $order);
        self::assertFalse(OWebsocket::off($second));
        self::assertTrue(OWebsocket::off($first));
        $this->connect(2);
        self::assertSame(['first', 'third', 'third', 'new'], $order);
        $next = OWebsocket::on(Event::ConnectionOpened, static function (Notification $event): void {});
        self::assertGreaterThan($second, $next);
        self::assertFalse(OWebsocket::off(-1));
    }

    /**
     * Throwing listeners cannot prevent subsequent listeners or socket cleanup;
     * each listener starts without context and logs omit exception details.
     * @return void
     */
    public function testListenerFailuresAreIsolatedAndLoggedWithoutSecrets(): void {
        $handler = new OWebsocketHandler();
        $first = $this->connect(1);
        $other = $this->connect(2);
        $seen = [];
        OWebsocket::on(Event::ConnectionError, static function (Notification $event) use (&$seen): void {
            $seen[] = OWebsocket::getCurrentConnectionId();
            OWebsocket::setCurrentConnectionId(2);
            throw new Error('private-listener-secret');
        });
        OWebsocket::on(Event::ConnectionError, static function (Notification $event) use (&$seen): void {
            $seen[] = OWebsocket::getCurrentConnectionId();
        });
        $log = tempnam(sys_get_temp_dir(), 'ws-hook-');
        self::assertIsString($log);
        $previous = ini_get('error_log');
        try {
            ini_set('error_log', $log);
            $handler->onError($first, new RuntimeException('private-transport-secret'));
            $contents = file_get_contents($log);
            self::assertIsString($contents);
            self::assertStringContainsString('Lifecycle listener', $contents);
            self::assertStringNotContainsString('private-listener-secret', $contents);
            self::assertStringNotContainsString('private-transport-secret', $contents);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
        self::assertSame([null, null], $seen);
        self::assertSame(1, $first->closeCalls);
        self::assertSame(2, OWebsocket::getCurrentConnectionId());
        OWebsocket::send('{}');
        self::assertSame(['{}'], $other->messages);
    }

    /**
     * Reentrant changes enqueue snapshots after the current event, rather than
     * interrupting the remaining listeners for that event.
     * @return void
     */
    public function testReentrantRevocationKeepsNotificationOrder(): void {
        $socket = $this->connect(1);
        $order = [];
        OWebsocket::on(Event::UserAssociated, static function (Notification $event) use (&$order): void {
            $order[] = 'associate-first';
            OWebsocket::clearUserData($event->user_id);
        });
        OWebsocket::on(Event::UserAssociated, static function (Notification $event) use (&$order): void {
            $order[] = 'associate-second';
        });
        foreach ([Event::UserDisassociated, Event::ConnectionClosed, Event::UserRevoked] as $type) {
            OWebsocket::on($type, static function (Notification $event) use (&$order): void {
                $order[] = $event->event->value;
            });
        }
        OWebsocket::setUserData(7, 'secret-token');
        self::assertSame(['associate-first', 'associate-second', 'user_disassociated', 'connection_closed', 'user_revoked'], $order);
        self::assertNull(OWebsocket::getUserData(7));
        self::assertSame(1, $socket->closeCalls);
        self::assertNull(OWebsocket::getCurrentConnectionId());
    }

    /**
     * A hook must not restore a socket that was removed and replaced with the same ID.
     * @return void
     */
    public function testHookDoesNotRestoreReplacedContext(): void {
        $handler = new OWebsocketHandler();
        $old = $this->connect(1);
        $replacement = new MemoryConnection(1);
        OWebsocket::on(Event::UserAssociated, static function (Notification $event) use ($handler, $old, $replacement): void {
            $handler->onClose($old);
            $handler->onOpen($replacement);
        });
        OWebsocket::setUserData(7, 'secret');
        self::assertNull(OWebsocket::getCurrentConnectionId());
        OWebsocket::send('{}');
        self::assertSame([], $replacement->messages);
        OWebsocket::broadcast('{}');
        self::assertSame(['{}'], $replacement->messages);
    }

    /**
     * Notifications expose only immutable scalar metadata and their event enum.
     * @return void
     */
    public function testNotificationDoesNotExposeCredentialsOrMutableSockets(): void {
        $this->connect(1);
        $notification = null;
        OWebsocket::on(Event::UserAssociated, static function (Notification $event) use (&$notification): void {
            $notification = $event;
        });
        OWebsocket::setUserData(7, 'private-token', ['private' => 'private-user-data']);
        self::assertInstanceOf(Notification::class, $notification);
        self::assertSame([
            'event' => Event::UserAssociated, 'connection_id' => 1, 'user_id' => 7,
            'user_connection_count' => 1, 'reason' => 'association',
        ], get_object_vars($notification));
        $this->expectException(Error::class);
        $notification->user_id = 99;
    }

    /**
     * Public logical removal emits a distinct reason without closing the transport.
     * @return void
     */
    public function testManualRemovalHasDistinctReason(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture');
        $events = [];
        $this->record($events);
        OWebsocket::removeConnection();
        OWebsocket::removeConnection();
        self::assertSame([
            [Event::UserDisassociated, 1, 7, 0, 'manual_remove', null],
            [Event::ConnectionClosed, 1, 7, 0, 'manual_remove', null],
        ], $events);
        self::assertSame(0, $socket->closeCalls);
    }

    /**
     * When legacy revalidation changes identity and a hook clears the new user,
     * the protected action must not run with a removed connection.
     * @return void
     */
    public function testProtectedDispatchAbortsWhenAssociationHookRevokesSocket(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        OWebsocket::setValidateMethod(static fn (string $token): array => ['id' => 8]);
        OWebsocketAction::register('guarded', LifecycleProbeComponent::class, true);
        LifecycleProbeComponent::$calls = 0;
        OWebsocket::on(Event::UserAssociated, static function (Notification $event): void {
            OWebsocket::clearUserData($event->user_id);
        });
        OWebsocket::handleMessage('{"action":"guarded","data":{}}');
        self::assertSame(0, LifecycleProbeComponent::$calls);
        self::assertSame(1, $socket->closeCalls);
        self::assertSame([], $socket->messages);
        self::assertNull(OWebsocket::getCurrentConnectionId());
    }

    /**
     * A hook changing the same socket's identity invalidates the authorization
     * snapshot for the current protected request.
     * @return void
     */
    public function testProtectedDispatchRejectsReassociationDuringHook(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        OWebsocket::setValidateMethod(static fn (string $token): array => ['id' => 8]);
        OWebsocketAction::register('guarded', LifecycleProbeComponent::class, true);
        LifecycleProbeComponent::$calls = 0;
        OWebsocket::on(Event::UserAssociated, static function (Notification $event): void {
            if ($event->user_id === 8) {
                OWebsocket::setCurrentConnectionId($event->connection_id);
                OWebsocket::setUserData(9, 'new-token');
            }
        });
        OWebsocket::handleMessage('{"action":"guarded","data":{}}');
        self::assertSame(0, LifecycleProbeComponent::$calls);
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'],
            json_decode($socket->messages[0], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(9, OWebsocket::getUserData()['id']);
    }
}
