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
}
