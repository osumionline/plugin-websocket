<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketHandler;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\MemoryConnection;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use RuntimeException;

/** Basic regression tests for the actual Ratchet message handler. */
final class OWebsocketHandlerTest extends WebsocketTestCase {
    /**
     * A message uses its sender and clears the context when it returns.
     * @return void
     */
    public function testMessageClearsCurrentConnection(): void {
        $handler = new OWebsocketHandler();
        $connection = new MemoryConnection(1);
        $handler->onOpen($connection);
        $handler->onMessage($connection, '{');
        self::assertSame(['status' => 'error', 'error' => 'invalid_json'], json_decode($connection->messages[0], true, 512, JSON_THROW_ON_ERROR));
        self::assertNull(OWebsocket::getCurrentConnectionId());
        OWebsocket::send('{}');
        self::assertCount(1, $connection->messages);
    }

    /**
     * A repeated close of another connection must preserve an active sender.
     * @return void
     */
    public function testClosePreservesDifferentCurrentConnection(): void {
        $handler = new OWebsocketHandler();
        $first = $this->connect(1);
        $second = $this->connect(2);
        OWebsocket::setCurrentConnectionId(1);
        $handler->onClose($second);
        $handler->onClose($second);
        self::assertSame(1, OWebsocket::getCurrentConnectionId());
        OWebsocket::send('{}');
        OWebsocket::broadcast('{}');
        self::assertSame(['{}', '{}'], $first->messages);
        self::assertSame([], $second->messages);
    }

    /**
     * Error cleanup works even if the transport does not trigger onClose.
     * @return void
     */
    public function testErrorClosesAndRemovesConnection(): void {
        $handler = new OWebsocketHandler();
        $connection = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        $handler->onError($connection, new RuntimeException('fixture error'));
        $handler->onClose($connection);
        self::assertSame(1, $connection->closeCalls);
        self::assertNull(OWebsocket::getCurrentConnectionId());
        self::assertNull(OWebsocket::getUserData(7));
        OWebsocket::broadcast('{}');
        self::assertSame([], $connection->messages);
    }

    /**
     * Nested dispatch must restore the outer action's live connection.
     * @return void
     */
    public function testNestedDispatchRestoresOuterContext(): void {
        $handler = new OWebsocketHandler();
        $first = $this->connect(1);
        $second = $this->connect(2);
        OWebsocket::setCurrentConnectionId(null);
        OWebsocket::withConnectionContext($first, static function () use ($handler, $second): void {
            self::assertSame(1, OWebsocket::getCurrentConnectionId());
            $handler->onMessage($second, '{');
            self::assertSame(1, OWebsocket::getCurrentConnectionId());
            OWebsocket::send('{}');
        });
        self::assertNull(OWebsocket::getCurrentConnectionId());
        self::assertSame(['{}'], $first->messages);
        self::assertSame(['status' => 'error', 'error' => 'invalid_json'], json_decode($second->messages[0], true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Restore the outer context even if a nested callback throws.
     * @return void
     */
    public function testNestedExceptionRestoresContext(): void {
        $first = $this->connect(1);
        $second = $this->connect(2);
        OWebsocket::setCurrentConnectionId(1);
        try {
            OWebsocket::withConnectionContext($second, static function (): void {
                self::assertSame(2, OWebsocket::getCurrentConnectionId());
                throw new RuntimeException('fixture failure');
            });
            self::fail('Expected nested exception.');
        } catch (RuntimeException $e) {
            self::assertSame('fixture failure', $e->getMessage());
        }
        self::assertSame(1, OWebsocket::getCurrentConnectionId());
        OWebsocket::send('{}');
        self::assertSame(['{}'], $first->messages);
        self::assertSame([], $second->messages);
    }

    /**
     * Do not restore an outer socket closed and replaced during nested dispatch.
     * @return void
     */
    public function testDoesNotRestoreReplacedOuterConnection(): void {
        $handler = new OWebsocketHandler();
        $first = $this->connect(1);
        $second = $this->connect(2);
        $replacement = new MemoryConnection(1);
        OWebsocket::setCurrentConnectionId(1);
        OWebsocket::withConnectionContext($second, static function () use ($handler, $first, $replacement): void {
            $handler->onClose($first);
            $handler->onOpen($replacement);
            self::assertSame(2, OWebsocket::getCurrentConnectionId());
        });
        self::assertNull(OWebsocket::getCurrentConnectionId());
        OWebsocket::send('{}');
        self::assertSame([], $replacement->messages);
    }

    /**
     * Late callbacks from a closed socket cannot affect its replacement.
     * @return void
     */
    public function testStaleCallbacksCannotAffectReusedIdentifier(): void {
        $handler = new OWebsocketHandler();
        $old = $this->connect(1);
        $handler->onClose($old);
        $new = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        $handler->onMessage($old, '{');
        $handler->onClose($old);
        $handler->onError($old, new RuntimeException('late error'));
        self::assertSame(1, OWebsocket::getCurrentConnectionId());
        self::assertSame(7, OWebsocket::getUserData()['id']);
        self::assertSame(0, $old->closeCalls);
        self::assertSame(0, $new->closeCalls);
        self::assertSame([], $new->messages);
        OWebsocket::send('{}');
        self::assertSame(['{}'], $new->messages);
    }

    /**
     * Repeated open notifications cannot erase the established association.
     * @return void
     */
    public function testDuplicateOpenPreservesAssociation(): void {
        OWebsocket::setValidateMethod(static fn (string $token): ?array => $token === 'fixture-token' ? ['id' => 7] : null);
        $handler = new OWebsocketHandler();
        $connection = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        $handler->onOpen($connection);
        self::assertSame(7, OWebsocket::getUserData()['id']);
        OWebsocket::sendToUser(7, '{}');
        self::assertSame(['{}'], $connection->messages);
    }

    /**
     * A different live object cannot overwrite an existing resource identifier.
     * @return void
     */
    public function testDuplicateLiveIdentifierIsRejected(): void {
        $handler = new OWebsocketHandler();
        $first = $this->connect(1);
        $other = new MemoryConnection(1);
        try {
            $handler->onOpen($other);
            self::fail('Expected duplicate identifier rejection.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('already registered', $e->getMessage());
        }
        OWebsocket::send('{}');
        self::assertSame(['{}'], $first->messages);
        self::assertSame([], $other->messages);
    }

    /**
     * Synchronous onClose/onError and repeated errors only request one close.
     * @return void
     */
    public function testReentrantErrorClosesOnlyOnce(): void {
        $handler = new OWebsocketHandler();
        $connection = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        $connection->onClose = static function () use ($handler, $connection): void {
            $handler->onClose($connection);
            $handler->onError($connection, new RuntimeException('nested error'));
        };
        $handler->onError($connection, new RuntimeException('outer error'));
        $handler->onError($connection, new RuntimeException('repeated error'));
        self::assertSame(1, $connection->closeCalls);
        self::assertNull(OWebsocket::getCurrentConnectionId());
        self::assertNull(OWebsocket::getUserData(7));
    }

    /**
     * Remove all user's registrations before closing, even if a close throws.
     * @return void
     */
    public function testClearUserHandlesReentrantAndFailedClose(): void {
        $handler = new OWebsocketHandler();
        $first = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        $second = $this->connect(2);
        OWebsocket::setUserData(7, 'fixture-token');
        $other = $this->connect(3);
        OWebsocket::setUserData(8, 'other-token');
        // PHPUnit assertions inside transport callbacks must not be masked by
        // the deliberate exception isolation in production. Capture observations.
        $observed = [];
        $first->onClose = static function () use ($handler, $first, $second, &$observed): void {
            $observed[] = OWebsocket::getUserData(7);
            OWebsocket::sendToUser(7, '{}');
            $observed[] = $second->messages;
            $handler->onClose($first);
            OWebsocket::clearUserData(7);
            throw new RuntimeException('fixture close failure');
        };
        $second->onClose = static function () use ($handler, $second): void {
            $handler->onClose($second);
        };
        OWebsocket::clearUserData(7);
        self::assertSame([null, []], $observed);
        self::assertSame(1, $first->closeCalls);
        self::assertSame(1, $second->closeCalls);
        self::assertSame(0, $other->closeCalls);
        self::assertSame(3, OWebsocket::getCurrentConnectionId());
        OWebsocket::broadcast('{}');
        self::assertSame([], $first->messages);
        self::assertSame([], $second->messages);
        self::assertSame(['{}'], $other->messages);
    }

    /**
     * Canonical numeric strings and integers must not duplicate user indexes.
     * @return void
     */
    public function testNumericIdentifierAliasesDoNotDuplicateConnections(): void {
        OWebsocket::setValidateMethod(static fn (string $token): ?array => $token === 'fixture-token' ? ['id' => 7] : null);
        $handler = new OWebsocketHandler();
        $first = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        OWebsocket::setCurrentConnectionId('1');
        OWebsocket::setUserData('7', 'fixture-token');
        $second = $this->connect(2);
        OWebsocket::setUserData(7, 'fixture-token');
        OWebsocket::sendToUser('7', '{}');
        self::assertSame(['{}'], $first->messages);
        self::assertSame(['{}'], $second->messages);
        $handler->onClose($first);
        self::assertNotNull(OWebsocket::getUserData(7));
        $handler->onClose($second);
        self::assertNull(OWebsocket::getUserData(7));
    }
}
