<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use Exception;
use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;

/** Internal Ratchet transport adapter for the existing OWebsocket dispatcher. */
final class OWebsocketHandler implements MessageComponentInterface {
    /**
     * Register an opened WebSocket connection.
     *
     * @param ConnectionInterface $conn Opened connection.
     * @return void
     */
    public function onOpen(ConnectionInterface $conn): void {
        OWebsocket::addConnection($conn);
    }

    /**
     * Dispatch the message in the context of its sending connection.
     * Do not log the raw incoming payload, which may contain credentials.
     *
     * @param ConnectionInterface $from Sending connection.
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
     * Remove a closed connection; preserve a different active message context
     * if closing another socket synchronously triggers this callback.
     *
     * @param ConnectionInterface $conn Closed connection.
     * @return void
     */
    public function onClose(ConnectionInterface $conn): void {
        $previous = OWebsocket::getCurrentConnectionId();
        OWebsocket::setCurrentConnectionId($conn->resourceId);
        try {
            OWebsocket::removeConnection();
        } finally {
            OWebsocket::setCurrentConnectionId($previous === $conn->resourceId ? null : $previous);
        }
    }

    /**
     * Close a failed connection and ensure its registration is removed even if
     * the transport has already called onClose or close itself fails.
     *
     * @param ConnectionInterface $conn Failed connection.
     * @param Exception $e Transport exception.
     * @return void
     */
    public function onError(ConnectionInterface $conn, Exception $e): void {
        try {
            $conn->close();
        } finally {
            $this->onClose($conn);
        }
    }
}
