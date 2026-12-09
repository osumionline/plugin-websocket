<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use InvalidArgumentException;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleEvent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;

/** Connection-local channel membership and lifecycle regression tests. */
final class OWebsocketChannelTest extends WebsocketTestCase {
    /**
     * Repeated joins and leaves are idempotent and empty channels disappear.
     * @return void
     */
    public function testMembershipIsIdempotent(): void {
        $this->connect(1);
        self::assertTrue(OWebsocket::joinChannel('room:12'));
        self::assertFalse(OWebsocket::joinChannel('room:12'));
        self::assertTrue(OWebsocket::joinChannel('Room:12'));
        self::assertSame(['room:12', 'Room:12'], OWebsocket::getConnectionChannels());
        self::assertSame([1], OWebsocket::getChannelConnections('room:12'));
        self::assertSame(2, OWebsocket::getDiagnostics()['channels']);
        self::assertTrue(OWebsocket::leaveChannel('room:12'));
        self::assertFalse(OWebsocket::leaveChannel('room:12'));
        self::assertSame([], OWebsocket::getChannelConnections('room:12'));
        self::assertSame(1, OWebsocket::removeConnectionFromAllChannels());
        self::assertSame(0, OWebsocket::getDiagnostics()['channels']);
        self::assertSame(0, OWebsocket::getDiagnostics()['channel_memberships']);
        self::assertSame(1, OWebsocket::getCurrentConnectionId());
    }

    /**
     * Two sockets of one user can subscribe independently without context changes.
     * @return void
     */
    public function testExplicitTargetsAndIndependentSessions(): void {
        $this->connect(1);
        OWebsocket::setUserData(7, 'first');
        $this->connect(2);
        OWebsocket::setUserData(7, 'second');
        self::assertTrue(OWebsocket::joinChannel('room:12', 1));
        self::assertTrue(OWebsocket::joinChannel('account:7'));
        self::assertSame(2, OWebsocket::getCurrentConnectionId());
        OWebsocket::setCurrentConnectionId(null);
        self::assertTrue(OWebsocket::joinChannel('room:12', 2));
        self::assertSame([1, 2], OWebsocket::getChannelConnections('room:12'));
        self::assertSame(['room:12'], OWebsocket::getConnectionChannels('1'));
        self::assertSame(['account:7', 'room:12'], OWebsocket::getConnectionChannels(2));
        self::assertTrue(OWebsocket::leaveChannel('room:12', 1));
        self::assertSame([2], OWebsocket::getChannelConnections('room:12'));
        self::assertSame(2, OWebsocket::removeConnectionFromAllChannels(2));
        self::assertNull(OWebsocket::getCurrentConnectionId());
    }

    /**
     * Missing targets do not create channels or accidentally select a different socket.
     * @return void
     */
    public function testMissingTargetsAreNoOps(): void {
        self::assertFalse(OWebsocket::joinChannel('room:12'));
        $this->connect(1);
        self::assertFalse(OWebsocket::joinChannel('room:12', 999));
        self::assertFalse(OWebsocket::leaveChannel('room:12', 999));
        self::assertSame([], OWebsocket::getConnectionChannels(999));
        self::assertSame(0, OWebsocket::removeConnectionFromAllChannels(999));
        self::assertSame([], OWebsocket::getChannelConnections('room:12'));
        self::assertSame(0, OWebsocket::getDiagnostics()['channels']);
    }

    /**
     * Invalid names are rejected consistently without allocating a membership.
     * @return void
     */
    public function testInvalidNamesAreRejected(): void {
        $this->connect(1);
        foreach (['', ' room', 'room ', '12', "room\n", 'room/*', str_repeat('a', 129)] as $name) {
            foreach ([OWebsocket::joinChannel(...), OWebsocket::leaveChannel(...), OWebsocket::getChannelConnections(...)] as $operation) {
                try {
                    $operation($name);
                    self::fail('Invalid channel accepted.');
                } catch (InvalidArgumentException $exception) {
                    self::assertSame('Invalid WebSocket channel name.', $exception->getMessage());
                }
            }
        }
        self::assertSame(0, OWebsocket::getDiagnostics()['channel_memberships']);
        self::assertTrue(OWebsocket::joinChannel(str_repeat('a', 128)));
    }

    /**
     * Identity changes and token rotations clear memberships before association hooks.
     * @return void
     */
    public function testCredentialChangesClearMemberships(): void {
        $this->connect(1);
        OWebsocket::joinChannel('anonymous');
        OWebsocket::setUserData(7, 'first');
        self::assertSame([], OWebsocket::getConnectionChannels());
        OWebsocket::joinChannel('room:12');
        OWebsocket::setUserData(7, 'first', ['changed' => true]);
        self::assertSame(['room:12'], OWebsocket::getConnectionChannels());
        OWebsocket::setUserData(7, 'second');
        self::assertSame([], OWebsocket::getConnectionChannels());
        OWebsocket::joinChannel('room:12');
        $observed = null;
        OWebsocket::on(OWebsocketLifecycleEvent::UserDisassociated, static function () use (&$observed): void {
            $observed = OWebsocket::getConnectionChannels(1);
        });
        OWebsocket::setUserData(8, 'second');
        self::assertSame([], $observed);
        self::assertSame([], OWebsocket::getConnectionChannels());
    }

    /**
     * Batch revocation removes all selected memberships before any listener runs.
     * @return void
     */
    public function testRevocationCleansMembershipsBeforeHooks(): void {
        foreach ([1, 2, 3] as $id) {
            $this->connect($id);
            OWebsocket::setUserData(7, $id === 3 ? 'other' : 'same');
            OWebsocket::joinChannel('room:12');
        }
        $snapshots = [];
        OWebsocket::on(OWebsocketLifecycleEvent::ConnectionClosed, static function () use (&$snapshots): void {
            $snapshots[] = OWebsocket::getChannelConnections('room:12');
        });
        self::assertSame(2, OWebsocket::revokeSession(7, 'same'));
        self::assertSame([[3], [3]], $snapshots);
        self::assertSame(1, OWebsocket::revokeUser(7));
        self::assertSame([], OWebsocket::getChannelConnections('room:12'));
        self::assertSame(0, OWebsocket::getDiagnostics()['channels']);
    }

    /**
     * A stale close callback cannot remove a new socket's memberships.
     * @return void
     */
    public function testStaleCloseDoesNotAffectReplacement(): void {
        $first = $this->connect(1);
        OWebsocket::joinChannel('room:12');
        self::assertTrue(OWebsocket::removeConnectionObject($first));
        $replacement = $this->connect(1);
        OWebsocket::joinChannel('room:12');
        self::assertFalse(OWebsocket::removeConnectionObject($first));
        self::assertSame([1], OWebsocket::getChannelConnections('room:12'));
        OWebsocket::closeConnectionObject($replacement);
        self::assertSame([], OWebsocket::getChannelConnections('room:12'));
        self::assertSame(1, $replacement->closeCalls);
    }

    /**
     * Timeouts, manual removal and normal close all prune the reverse index.
     * @return void
     */
    public function testOtherRemovalPathsPruneChannels(): void {
        $one = $this->connect(1);
        OWebsocket::joinChannel('room:12');
        $two = $this->connect(2);
        OWebsocket::joinChannel('room:12');
        $this->connect(3);
        OWebsocket::joinChannel('room:12');
        OWebsocket::removeConnection();
        OWebsocket::timeoutConnectionObject($one);
        self::assertSame([2], OWebsocket::getChannelConnections('room:12'));
        OWebsocket::authenticationTimeoutConnectionObject($two);
        self::assertSame(0, OWebsocket::getDiagnostics()['channel_memberships']);
    }

    /**
     * Membership alone is not authorization and never consults the validator.
     * @return void
     */
    public function testRegistryDoesNotAuthorizeOrExposeNamesInDiagnostics(): void {
        $this->connect(1);
        $calls = 0;
        OWebsocket::setValidateMethod(static function () use (&$calls): ?array { $calls++; return null; });
        OWebsocket::joinChannel('secret-room');
        self::assertFalse(OWebsocket::hasUserData());
        self::assertSame(0, $calls);
        self::assertSame(1, OWebsocket::getDiagnostics()['channel_memberships']);
        self::assertStringNotContainsString('secret-room', json_encode(OWebsocket::getDiagnostics(), JSON_THROW_ON_ERROR));
        self::assertTrue(OWebsocket::leaveChannel('secret-room'));
        self::assertSame(0, $calls);
    }
}
