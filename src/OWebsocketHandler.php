<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use Exception;
use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;

/** Internal Ratchet transport adapter for the existing OWebsocket dispatcher. */
final class OWebsocketHandler implements MessageComponentInterface {
    /**
     * Attach optional protocol heartbeat monitoring to this handler.
     * @param OWebsocketHeartbeat|null $heartbeat Heartbeat for the current server run.
     * @param OWebsocketAdmission|null $admission Admission registry for the current run.
     * @return void
     */
    public function __construct(private readonly ?OWebsocketHeartbeat $heartbeat = null, private readonly ?OWebsocketAdmission $admission = null) {}

    /**
     * Register an opened WebSocket connection.
     *
     * @param ConnectionInterface $conn Opened connection.
     * @return void
     */
    public function onOpen(ConnectionInterface $conn): void {
        if ($this->admission !== null && !$this->admission->upgraded($conn)) {
            $conn->close();
            return;
        }
        OWebsocket::addConnection($conn);
        $this->heartbeat?->track($conn);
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
        OWebsocket::withConnectionContext($from, static function () use ($msg): void {
            OWebsocket::handleMessage((string) $msg);
        });
    }

    /**
     * Remove a closed connection; preserve a different active message context
     * if closing another socket synchronously triggers this callback.
     *
     * @param ConnectionInterface $conn Closed connection.
     * @return void
     */
    public function onClose(ConnectionInterface $conn): void {
        $this->heartbeat?->forget($conn);
        OWebsocket::removeConnectionObject($conn);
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
        $this->heartbeat?->forget($conn);
        OWebsocket::closeConnectionObject($conn);
    }
}
