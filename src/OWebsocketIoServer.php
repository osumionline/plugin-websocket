<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use Closure;
use Ratchet\MessageComponentInterface;
use Ratchet\Server\IoServer;
use React\EventLoop\LoopInterface;
use React\Socket\ServerInterface;
use Throwable;

/** @internal Reject excess TCP peers before Ratchet attaches its HTTP parser. */
final class OWebsocketIoServer extends IoServer {
    /**
     * Compose Ratchet with an admission policy and the server's transport tracker.
     * @param MessageComponentInterface $app HTTP stack.
     * @param ServerInterface $socket TCP listener.
     * @param LoopInterface $loop Shared loop.
     * @param OWebsocketAdmission $admission Connection quota registry.
     * @param Closure $track_peer Callback registering admitted peers for shutdown.
     * @return void
     */
    public function __construct(MessageComponentInterface $app, ServerInterface $socket, LoopInterface $loop, private readonly OWebsocketAdmission $admission, private readonly Closure $track_peer) {
        parent::__construct($app, $socket, $loop);
    }

    /**
     * Reject over-capacity transports without creating a Ratchet decorator.
     * @param \React\Socket\ConnectionInterface $conn Accepted TCP transport.
     * @return void
     */
    public function handleConnect($conn): void {
        try {
            if ($this->admission->accept($conn)) {
                ($this->track_peer)($conn);
                parent::handleConnect($conn);
                // IoServer 0.4.4 exposes the exact decorator on the accepted peer.
                $this->admission->bind($conn, $conn->decor);
                return;
            }
            OWebsocket::debug('tcp_admission_denied', 'TCP admission denied.');
        } catch (Throwable) {
            OWebsocketLogger::write('error', 'admission_failed', 'TCP admission failed.');
        }
        try {
            $conn->close();
        } catch (Throwable) {
            OWebsocketLogger::write('error', 'tcp_close_failed', 'TCP transport close failed after admission.');
        }
    }
}
