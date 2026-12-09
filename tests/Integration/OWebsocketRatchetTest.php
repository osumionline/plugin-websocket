<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Integration;

use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\LocalClient;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\LocalServer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Real local transport tests; production start() is separately characterized. */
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
     * TCP EOF eventually removes the closed socket through the test adapter.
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
     * Characterize the actual production handler's private debug() access.
     * This test must become a successful production-handshake test in hito 2.
     * @return void
     */
    #[Group('legacy')]
    public function testLegacyStartFailsOnPrivateDebugCall(): void {
        // Ratchet App 0.4.4 also binds fixed TCP 8843. Do not disturb an existing service.
        $flashProbe = @stream_socket_server('tcp://0.0.0.0:8843', $errno, $error);
        if ($flashProbe === false) {
            self::markTestSkipped('Legacy Ratchet Flash port 8843 is unavailable: ' . $error);
        }
        fclose($flashProbe);
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($probe);
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        self::assertGreaterThan(0, $port);
        $this->server = new LocalServer(true, $port);
        $stream = $this->server->connect();
        try {
            LocalClient::writeHandshake($stream, $port);
            self::assertSame(23, $this->server->awaitExit(), $this->server->output());
            self::assertStringContainsString('FIXTURE_EXCEPTION Error: Call to private method', $this->server->output());
            self::assertStringContainsString('OWebsocket::debug()', $this->server->output());
        } finally {
            fclose($stream);
        }
    }
}
