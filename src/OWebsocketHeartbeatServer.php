<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use Psr\Http\Message\RequestInterface;
use Ratchet\ConnectionInterface;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\FrameInterface;
use Ratchet\WebSocket\WsConnection;
use Ratchet\WebSocket\WsServer;
use Throwable;

/** @internal Gate upgrades and observe pongs while leaving framing and negotiation to Ratchet. */
final class OWebsocketHeartbeatServer extends WsServer {
    private readonly OWebsocketHandler $handler;
    private readonly array $inbound_limits;

    /**
     * Decorate the production handler with the heartbeat of this server run.
     * @param OWebsocketHeartbeat $heartbeat Heartbeat registry.
     * @param OWebsocketOriginPolicy $origin_policy Validated upgrade policy.
     * @param OWebsocketAdmission|null $admission Admission policy.
     * @param array<string,mixed> $inbound_limits Inbound policy configuration.
     * @return void
     */
    public function __construct(private readonly OWebsocketHeartbeat $heartbeat, private readonly OWebsocketOriginPolicy $origin_policy, private readonly ?OWebsocketAdmission $admission = null, array $inbound_limits = []) {
        $this->inbound_limits = OWebsocketInboundLimits::settings($inbound_limits);
        $this->handler = new OWebsocketHandler($heartbeat, $admission);
        parent::__construct($this->handler);
    }

    /**
     * Reject disallowed origins before negotiation, registration or heartbeat.
     * @param ConnectionInterface $conn Raw HTTP connection.
     * @param RequestInterface|null $request Parsed upgrade request from Ratchet.
     * @return void
     */
    public function onOpen(ConnectionInterface $conn, ?RequestInterface $request = null): void {
        if ($request !== null && $this->origin_policy->allows($request->getHeader('Origin'))) {
            if ($this->admission === null || $this->admission->allowsUpgrade($conn)) {
                parent::onOpen($conn, $request);
                if ($this->connections->contains($conn)) {
                    $context = $this->connections[$conn];
                    $ws = $context->connection;
                    if (OWebsocket::isRegisteredConnection($ws) && !$conn->WebSocket->closing) {
                        try {
                            // Ratchet 0.4.4 exposes the ConnContext buffer but not its limits.
                            // Replace only the unused parser; no network data has arrived yet.
                            $context->buffer = new OWebsocketInboundBuffer(
                                new OWebsocketInboundLimits($this->inbound_limits),
                                static fn (): bool => OWebsocket::isRegisteredConnection($ws) && !$conn->WebSocket->closing,
                                fn (string $message) => $this->handler->onMessage($ws, $message),
                                fn (FrameInterface $frame) => $this->onControlFrame($frame, $ws)
                            );
                        } catch (Throwable) {
                            OWebsocketLogger::write('error', 'inbound_buffer_failed', 'WebSocket input buffer initialization failed.');
                            OWebsocket::closeConnectionObject($ws);
                            $this->admission?->closeAfterGrace($ws);
                        }
                    }
                }
                return;
            }
            OWebsocket::debug('upgrade_capacity_denied', 'WebSocket upgrade capacity exhausted.');
            $status = '503 Service Unavailable';
        } else {
            OWebsocket::debug('upgrade_origin_denied', 'WebSocket upgrade origin denied.');
            $status = '403 Forbidden';
        }
        try {
            $conn->send("HTTP/1.1 $status\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
        } catch (Throwable) {
            OWebsocketLogger::write('error', 'upgrade_response_failed', 'WebSocket rejection response failed.');
        } finally {
            try {
                $conn->close();
            } catch (Throwable) {
                OWebsocketLogger::write('error', 'tcp_close_failed', 'TCP transport close failed after upgrade rejection.');
            }
        }
    }

    /**
     * Ignore data on a connection that was never upgraded (including rejection).
     * @param ConnectionInterface $from Raw transport connection.
     * @param mixed $msg Incoming transport bytes.
     * @return void
     */
    public function onMessage(ConnectionInterface $from, $msg): void {
        if (!$this->connections->contains($from)) {
            return;
        }
        $ws = $this->connections[$from]->connection;
        if (!OWebsocket::isRegisteredConnection($ws) || $from->WebSocket->closing) {
            return;
        }
        try {
            parent::onMessage($from, $msg);
        } catch (OWebsocketInboundViolation $violation) {
            if ($violation->close_code !== 0 && OWebsocket::isRegisteredConnection($ws)) {
                OWebsocket::debug('inbound_limit_exceeded', 'WebSocket input limit exceeded.');
                OWebsocket::rejectInboundConnection($ws, $violation);
                $this->admission?->closeAfterGrace($ws);
            }
        } catch (Throwable) {
            OWebsocketLogger::write('error', 'inbound_processing_failed', 'WebSocket input processing failed.');
            OWebsocket::closeConnectionObject($ws);
            $this->admission?->closeAfterGrace($ws);
        }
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
