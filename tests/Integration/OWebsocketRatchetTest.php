<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Integration;

use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\LocalClient;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\LocalServer;
use PHPUnit\Framework\TestCase;

/** Real local transport tests through the public production start(). */
final class OWebsocketRatchetTest extends TestCase {
    private ?LocalServer $server = null;
    /** @var list<LocalClient> */
    private array $clients = [];

    /**
     * Always close clients before stopping the owned subprocess.
     * @return void
     */
    protected function tearDown(): void {
        try {
            foreach ($this->clients as $client) {
                $client->close();
            }
        } finally {
            try {
                $this->server?->stop();
            } finally {
                parent::tearDown();
            }
        }
    }

    /**
     * Open another client to the same ephemeral test server.
     * @return LocalClient Connected and upgraded client.
     */
    private function client(): LocalClient {
        $this->server ??= new LocalServer();
        $client = new LocalClient($this->server);
        $this->clients[] = $client;
        return $client;
    }

    /**
     * Upgrade over TCP and dispatch to a real OFW component and template.
     * @return void
     */
    public function testUpgradeAndNativeComponent(): void {
        $client = $this->client();
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 42, 'userId' => 0],
            $client->request('counter', ['number' => 42]));
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 0, 'userId' => 0],
            $client->request('counter'));
    }

    /**
     * Invalid application messages must not disconnect the real transport.
     * @return void
     */
    public function testInvalidMessagesAndRecovery(): void {
        $client = $this->client();
        self::assertSame(['status' => 'error', 'error' => 'invalid_json'], $client->rawRequest('{'));
        self::assertSame(['status' => 'error', 'error' => 'unknown_action'], $client->request('missing'));
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 3, 'userId' => 0],
            $client->request('counter', ['number' => 3]));
    }

    /**
     * Protected actions reject an anonymous peer and accept an authenticated peer.
     * @return void
     */
    public function testAuthenticationOverTransport(): void {
        $client = $this->client();
        $unauthorized = ['status' => 'error', 'error' => 'unauthorized'];
        self::assertSame($unauthorized, $client->request('private-counter'));
        self::assertSame($unauthorized, $client->request('login', ['token' => 'fixture-invalid']));
        self::assertSame(['status' => 'ok'], $client->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 5, 'userId' => 7],
            $client->request('private-counter', ['number' => 5]));
    }

    /**
     * Independent real sockets retain their respective user identities.
     * @return void
     */
    public function testTwoConnectionsRemainIsolated(): void {
        $first = $this->client();
        $second = $this->client();
        self::assertSame(['status' => 'ok'], $first->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'], $second->request('private-counter'));
        self::assertSame(['status' => 'ok'], $second->request('login', ['token' => 'fixture-b']));
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 11, 'userId' => 7],
            $first->request('private-counter', ['number' => 11]));
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 22, 'userId' => 8],
            $second->request('private-counter', ['number' => 22]));
    }

    /**
     * Ratchet responds to a protocol ping without dispatching a JSON action.
     * @return void
     */
    public function testProtocolPingPong(): void {
        $client = $this->client();
        self::assertSame('fixture-ping', $client->ping('fixture-ping'));
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 0, 'userId' => 0],
            $client->request('counter'));
    }

    /**
     * TCP EOF eventually removes the closed socket through the production handler.
     * @return void
     */
    public function testAbruptTcpCloseRemovesConnection(): void {
        $first = $this->client();
        $second = $this->client();
        self::assertSame(['connections' => 2], $first->request('connection-count'));
        $second->close();
        $deadline = microtime(true) + 2.0;
        do {
            $response = $first->request('connection-count');
            if ($response === ['connections' => 1]) {
                self::assertSame(['connections' => 1], $response);
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::assertSame(['connections' => 1], $response);
    }

    /**
     * Two public start() instances can bind distinct ephemeral ports on the
     * same machine; neither needs Ratchet App's fixed Flash port.
     * @return void
     */
    public function testTwoProductionServersCanRunTogether(): void {
        $first = $this->client();
        $other = new LocalServer();
        try {
            $second = new LocalClient($other);
            try {
                self::assertNotSame($this->server->port, $other->port);
                self::assertSame(['connections' => 1], $first->request('connection-count'));
                self::assertSame(['connections' => 1], $second->request('connection-count'));
            } finally {
                $second->close();
            }
        } finally {
            $other->stop();
        }
    }

    /**
     * A timer registered during a real action pushes a user-specific event
     * on the production server loop without another client request.
     * @return void
     */
    public function testTimerPushesWithoutIncomingMessage(): void {
        $first = $this->client();
        $other = $this->client();
        self::assertSame(['status' => 'ok'], $first->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'ok'], $other->request('login', ['token' => 'fixture-b']));
        self::assertSame(['status' => 'ok'], $first->request('timer-probe'));
        self::assertSame(['event' => 'fixture-timer', 'context' => null, 'startupRuns' => 1], $first->receiveJson());
        // If a notification leaked to the other user, it would be read instead of this response.
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 6, 'userId' => 8],
            $other->request('private-counter', ['number' => 6]));
    }

    /**
     * Returning from production start() cancels application-owned timers.
     * The fixture stops ReactPHP directly; graceful stop follows in block 2.5.
     * @return void
     */
    public function testStartReturnCancelsApplicationTimers(): void {
        $client = $this->client();
        self::assertSame(['status' => 'ok'], $client->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'ok'], $client->request('timer-probe', ['stop' => true]));
        self::assertSame(0, $this->server->awaitExit(), $this->server->output());
        self::assertStringContainsString('FIXTURE_TIMERS_CLEARED', $this->server->output());
    }

    /**
     * Production transport emits anonymous opens, distinct associations, and
     * one logical close for an abrupt TCP disconnect; no callback leaks context.
     * @return void
     */
    public function testLifecycleHooksWithRealConnections(): void {
        $first = $this->client();
        $second = $this->client();
        self::assertSame(['status' => 'ok'], $first->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'ok'], $second->request('login', ['token' => 'fixture-a']));
        $second->close();
        $deadline = microtime(true) + 2.0;
        do {
            $response = $first->request('lifecycle-probe');
            $events = $response['events'] ?? [];
            if (count($events) >= 6) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::assertSame(['connection_opened', 'connection_opened', 'user_associated', 'user_associated',
            'user_disassociated', 'connection_closed'], array_column($events, 'event'));
        self::assertSame([null, null, 7, 7, 7, 7], array_column($events, 'userId'));
        self::assertSame([null, null, 1, 2, 1, 1], array_column($events, 'count'));
        self::assertSame(['open', 'open', 'association', 'association', 'transport_closed', 'transport_closed'], array_column($events, 'reason'));
        self::assertSame([null, null, null, null, null, null], array_column($events, 'context'));
        $firstId = $events[0]['connectionId'];
        $secondId = $events[1]['connectionId'];
        self::assertNotSame($firstId, $secondId);
        self::assertSame([$firstId, $secondId, $firstId, $secondId, $secondId, $secondId], array_column($events, 'connectionId'));
    }

    /**
     * A different path must not be upgraded; the configured route still works.
     * @return void
     */
    public function testRejectsWrongPath(): void {
        $this->assertRouteRejected('/wrong', 'localhost');
    }

    /**
     * A different HTTP host must not be upgraded; this is not an Origin check.
     * @return void
     */
    public function testRejectsWrongHost(): void {
        $this->assertRouteRejected('/fixture', 'other.invalid');
    }

    /**
     * Verify a real HTTP routing rejection without a WebSocket upgrade.
     * @param string $path Requested path.
     * @param string $host Requested HTTP host.
     * @return void
     */
    private function assertRouteRejected(string $path, string $host): void {
        $this->server = new LocalServer();
        $stream = $this->server->connect();
        try {
            LocalClient::writeHandshake($stream, $this->server->port, $path, $host);
            $status = fgets($stream, 1024);
            self::assertIsString($status, $this->server->output());
            self::assertMatchesRegularExpression('/^HTTP\/1\.[01] 404\b/', $status);
        } finally {
            fclose($stream);
        }
        $client = $this->client();
        self::assertSame(['connections' => 1], $client->request('connection-count'));
    }
}
