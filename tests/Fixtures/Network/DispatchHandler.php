<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;

/** Test-only transport adapter; not the production handler inside start(). */
final class DispatchHandler implements MessageComponentInterface {
    /**
     * Register a real Ratchet connection with the existing dispatcher.
     * @param ConnectionInterface $conn Opened socket.
     * @return void
     */
    public function onOpen(ConnectionInterface $conn): void {
        OWebsocket::addConnection($conn);
    }

    /**
     * Dispatch one incoming message using the existing public API.
     * @param ConnectionInterface $from Sending socket.
     * @param mixed $msg Incoming Ratchet payload.
     * @return void
     */
    public function onMessage(ConnectionInterface $from, $msg): void {
        OWebsocket::setCurrentConnectionId($from->resourceId);
        try {
            OWebsocket::handleMessage((string) $msg);
        } finally {
            OWebsocket::setCurrentConnectionId(null);
        }
    }

    /**
     * Remove a connection after a real transport close.
     * @param ConnectionInterface $conn Closed socket.
     * @return void
     */
    public function onClose(ConnectionInterface $conn): void {
        OWebsocket::setCurrentConnectionId($conn->resourceId);
        try {
            OWebsocket::removeConnection();
        } finally {
            OWebsocket::setCurrentConnectionId(null);
        }
    }

    /**
     * Close an errored transport and let Ratchet deliver onClose.
     * @param ConnectionInterface $conn Failed socket.
     * @param \Exception $e Transport exception.
     * @return void
     */
    public function onError(ConnectionInterface $conn, \Exception $e): void {
        $conn->close();
    }
}
