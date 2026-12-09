<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;

/** Regression coverage of connection, user and sending APIs. */
final class OWebsocketConnectionTest extends WebsocketTestCase {
    /**
     * Track the current connection identifier.
     *
     * @return void
     */
    public function testConnectionContext(): void {
        $this->connect(1);
        self::assertSame(1, OWebsocket::getCurrentConnectionId());
        self::assertFalse(OWebsocket::hasUserData());
        self::assertNull(OWebsocket::getUserData());
    }

    /**
     * Associate user metadata and preserve reserved keys.
     *
     * @return void
     */
    public function testAssociateUser(): void {
        $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token', ['id' => 999, 'token' => 'ignored', 'name' => 'Test']);
        self::assertTrue(OWebsocket::hasUserData());
        self::assertSame(7, OWebsocket::getUserData()['id']);
        self::assertSame('Test', OWebsocket::getUserData(7)['name']);
    }

    /**
     * Send only to the current connection.
     *
     * @return void
     */
    public function testSendCurrent(): void {
        $first = $this->connect(1);
        $second = $this->connect(2);
        OWebsocket::send('{"ok":true}');
        self::assertSame([], $first->messages);
        self::assertSame(['{"ok":true}'], $second->messages);
    }

    /**
     * Do not send when no connection is current.
     *
     * @return void
     */
    public function testSendWithoutContext(): void {
        $connection = $this->connect(1);
        OWebsocket::setCurrentConnectionId(null);
        OWebsocket::send('{}');
        self::assertSame([], $connection->messages);
    }

    /**
     * Do not send invalid JSON through any sending API.
     *
     * @return void
     */
    public function testRejectInvalidOutboundJson(): void {
        $connection = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        OWebsocket::send('bad');
        OWebsocket::sendToUser(7, 'bad');
        OWebsocket::broadcast('bad');
        OWebsocket::broadcastAuthenticated('bad');
        self::assertSame([], $connection->messages);
    }

    /**
     * Deliver a user message to each of that user’s connections only.
     *
     * @return void
     */
    public function testSendToMultipleConnections(): void {
        OWebsocket::setValidateMethod(static fn (string $token): ?array => match ($token) {
            'fixture-token' => ['id' => 7],
            'other-token' => ['id' => 8],
            default => null,
        });
        $first = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        $second = $this->connect(2);
        OWebsocket::setUserData(7, 'fixture-token');
        $other = $this->connect(3);
        OWebsocket::setUserData(8, 'other-token');
        OWebsocket::setCurrentConnectionId(null);
        OWebsocket::sendToUser(7, '{}');
        self::assertSame(['{}'], $first->messages);
        self::assertSame(['{}'], $second->messages);
        self::assertSame([], $other->messages);
    }

    /**
     * Do not duplicate a connection when associating the same user twice.
     *
     * @return void
     */
    public function testRepeatedAssociation(): void {
        OWebsocket::setValidateMethod(static fn (string $token): ?array => $token === 'fixture-token' ? ['id' => 7] : null);
        $connection = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        OWebsocket::setUserData(7, 'fixture-token');
        OWebsocket::sendToUser(7, '{}');
        self::assertSame(['{}'], $connection->messages);
    }

    /**
     * Send a global broadcast to all connections.
     *
     * @return void
     */
    public function testBroadcast(): void {
        $first = $this->connect(1);
        $second = $this->connect(2);
        OWebsocket::broadcast('{}');
        self::assertSame(['{}'], $first->messages);
        self::assertSame(['{}'], $second->messages);
    }

    /**
     * Keep the user until its final connection is removed.
     *
     * @return void
     */
    public function testRemoveConnection(): void {
        OWebsocket::setValidateMethod(static fn (string $token): ?array => $token === 'fixture-token' ? ['id' => 7] : null);
        $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        $second = $this->connect(2);
        OWebsocket::setUserData(7, 'fixture-token');
        OWebsocket::setCurrentConnectionId(1);
        OWebsocket::removeConnection();
        self::assertNotNull(OWebsocket::getUserData(7));
        OWebsocket::sendToUser(7, '{}');
        self::assertSame(['{}'], $second->messages);
        OWebsocket::setCurrentConnectionId(2);
        OWebsocket::removeConnection();
        self::assertNull(OWebsocket::getUserData(7));
    }

    /**
     * Close all connections of a user without closing other users.
     *
     * @return void
     */
    public function testClearUser(): void {
        $first = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        $second = $this->connect(2);
        OWebsocket::setUserData(7, 'fixture-token');
        $other = $this->connect(3);
        OWebsocket::setUserData(8, 'other-token');
        OWebsocket::clearUserData(7);
        self::assertSame(1, $first->closeCalls);
        self::assertSame(1, $second->closeCalls);
        self::assertSame(0, $other->closeCalls);
        self::assertNull(OWebsocket::getUserData(7));
        self::assertNotNull(OWebsocket::getUserData(8));
        OWebsocket::broadcast('{}');
        self::assertSame([], $first->messages);
        self::assertSame([], $second->messages);
        self::assertSame(['{}'], $other->messages);
    }

    /**
     * Treat clearing or sending to an unknown user as a no-op.
     *
     * @return void
     */
    public function testClearMissingUser(): void {
        $connection = $this->connect(1);
        OWebsocket::clearUserData(999);
        OWebsocket::sendToUser(999, '{}');
        self::assertSame(0, $connection->closeCalls);
        self::assertSame([], $connection->messages);
    }

    /**
     * Remove the old user association when changing identity.
     *
     * @return void
     */
    public function testChangeUser(): void {
        OWebsocket::setValidateMethod(static fn (string $token): ?array => match ($token) {
            'first-token' => ['id' => 7],
            'second-token' => ['id' => 8],
            default => null,
        });
        $connection = $this->connect(1);
        OWebsocket::setUserData(7, 'first-token');
        OWebsocket::setUserData(8, 'second-token');
        self::assertNull(OWebsocket::getUserData(7));
        OWebsocket::sendToUser(7, '{}');
        self::assertSame([], $connection->messages);
        OWebsocket::sendToUser(8, '{}');
        self::assertSame(['{}'], $connection->messages);
    }

    /**
     * Send an authenticated broadcast only to associated, valid users.
     *
     * @return void
     */
    public function testAuthenticatedBroadcast(): void {
        $anonymous = $this->connect(1);
        $authenticated = $this->connect(2);
        OWebsocket::setValidateMethod(static fn (string $token): ?array => $token === 'valid' ? ['id' => 7] : null);
        OWebsocket::setUserData(7, 'valid');
        OWebsocket::broadcastAuthenticated('{}');
        self::assertSame([], $anonymous->messages);
        self::assertSame(['{}'], $authenticated->messages);
    }

}
