<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\FrameInterface;
use Ratchet\WebSocket\WsConnection;
use Ratchet\WebSocket\WsServer;

/** @internal Observe protocol pongs while leaving framing and negotiation to Ratchet. */
final class OWebsocketHeartbeatServer extends WsServer {
    /**
     * Decorate the production handler with the heartbeat of this server run.
     * @param OWebsocketHeartbeat $heartbeat Heartbeat registry.
     * @return void
     */
    public function __construct(private readonly OWebsocketHeartbeat $heartbeat) {
        parent::__construct(new OWebsocketHandler($heartbeat));
    }

    /**
     * Match pong control frames; let Ratchet handle all other control frames.
     * @param FrameInterface $frame Decoded control frame from Ratchet.
     * @param WsConnection $conn WebSocket connection that sent it.
     * @return void
     */
    public function onControlFrame(FrameInterface $frame, WsConnection $conn): void {
        if ($frame->getOpcode() === Frame::OP_PONG) {
            $this->heartbeat->pong($conn, $frame->getPayload());
            return;
        }
        parent::onControlFrame($frame, $conn);
    }
}
