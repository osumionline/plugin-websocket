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
     * Strict shape and configured depth reject messages before OFW dispatch,
     * while valid empty objects and shallow nested values keep the socket usable.
     * @return void
     */
    public function testStrictEnvelopeAndConfiguredDepthWithRealPeer(): void {
        $this->server = new LocalServer('json-depth');
        $client = $this->client();
        $bad = ['status' => 'error', 'error' => 'bad_request'];
        foreach (['[]', '{"action":"counter","data":[]}', '{"action":"counter","data":{"0":1}}',
            '{"action":"private-counter","data":[]}'] as $message) {
            self::assertSame($bad, $client->rawRequest($message));
        }
        self::assertSame(['status' => 'error', 'error' => 'invalid_json'],
            $client->rawRequest('{"action":"counter","data":{"nested":[[]]}}'));
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 0, 'userId' => 0],
            $client->rawRequest('{"action":"counter","data":{}}'));
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 42, 'userId' => 0],
            $client->rawRequest('{"action":"counter","data":{"number":42,"nested":[]}}'));
        self::assertSame(['status' => 'error', 'error' => 'unknown_action'], $client->request('missing'));
    }

    /**
     * Correlate native errors in pipelined requests without affecting another socket.
     * @return void
     */
    public function testCorrelatedDispatcherErrorsWithRealPeers(): void {
        $this->server = new LocalServer('error-correlation');
        $first = $this->client();
        $second = $this->client();
        $first->sendFrames([
            [1, '{"action":"missing","data":{"requestId":"first"}}', true],
            [1, '{"action":"private-counter","data":{"requestId":"second"}}', true],
            [1, '{"action":"counter","data":{"number":42,"requestId":"success"}}', true],
            [1, '{"action":"broken","data":{"requestId":"third"}}', true],
            [1, '{"action":"invalid-response","data":{"requestId":"fourth"}}', true],
        ]);
        self::assertSame(['status' => 'error', 'error' => 'unknown_action', 'meta' => ['requestId' => 'first']], $first->receiveJson());
        self::assertSame(['status' => 'error', 'error' => 'unauthorized', 'meta' => ['requestId' => 'second']], $first->receiveJson());
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 42, 'userId' => 0], $first->receiveJson());
        self::assertSame(['status' => 'error', 'error' => 'server_error', 'meta' => ['requestId' => 'third']], $first->receiveJson());
        self::assertSame(['status' => 'error', 'error' => 'invalid_response', 'meta' => ['requestId' => 'fourth']], $first->receiveJson());
        self::assertSame(['status' => 'error', 'error' => 'bad_request', 'meta' => ['requestId' => 'fifth']],
            $second->rawRequest('{"data":{"requestId":"fifth"}}'));
        self::assertSame(['status' => 'error', 'error' => 'invalid_json'], $second->rawRequest('{"data":{"requestId":"partial"}'));
        self::assertSame(['status' => 'error', 'error' => 'unknown_action'],
            $first->rawRequest('{"action":"missing","data":{"requestId":"ambiguous","\\u0072equestId":"other"}}'));
        self::assertSame(['status' => 'error', 'error' => 'unknown_action'], $second->request('missing'));
        self::assertSame('ok', $first->request('counter')['status']);
        self::assertStringNotContainsString('fixture-private-error', $this->server->output());
    }

    /**
     * Strict analysis and optional contracts work on real WebSocket messages and OFW requests.
     * @return void
     */
    public function testStrictOriginalJsonWithRealPeers(): void {
        $this->server = new LocalServer('strict-json');
        $first = $this->client();
        $second = $this->client();
        $first->sendFrames([
            [1, '{"action":"counter","data":{"requestId":"a","number":1,"\u006eumber":2}}', true],
            [1, '{"action":"private-counter","data":{"requestId":"b"},"extra":true}', true],
            [1, '{"action":"counter","data":{"requestId":"c"},"extra":true}', true],
            [1, '{"action":"original-json","data":{"object":{},"list":[],"number":9223372036854775808,"string":"25","null":null,"boolean":false}}', true],
        ]);
        self::assertSame(['status'=>'error','error'=>'bad_request'], $first->receiveJson());
        self::assertSame(['status'=>'error','error'=>'unauthorized','meta'=>['requestId'=>'b']], $first->receiveJson());
        self::assertSame(['status'=>'error','error'=>'bad_request','meta'=>['requestId'=>'c']], $first->receiveJson());
        self::assertSame(['typed'=>true,'object'=>'object','list'=>'array','number'=>'9223372036854775808','string'=>'25','null'=>'null','boolean'=>false,'missing'=>true,'legacyEmpty'=>true], $first->receiveJson());
        self::assertSame(['status'=>'ok'], $second->request('login', ['token'=>'fixture-b']));
        self::assertSame(['status'=>'ok','calls'=>1,'number'=>42,'userId'=>8], $second->request('private-counter',['number'=>42]));
        self::assertSame(['status'=>'error','error'=>'invalid_json'], $first->rawRequest('{"action":"counter"'));
        self::assertSame(['status'=>'ok','calls'=>1,'number'=>3,'userId'=>0], $first->request('counter',['number'=>3]));
    }

    /**
     * Real transport counts distinguish logical associations from admission slots.
     * @return void
     */
    public function testAggregateDiagnosticsWithRealPeers(): void {
        $first = $this->client();
        $second = $this->client();
        $before = $first->request('connection-count', ['diagnostics' => true]);
        self::assertTrue($before['running']);
        self::assertFalse($before['stopping']);
        self::assertSame(2, $before['connections']);
        self::assertSame(2, $before['tcp_connections']);
        self::assertSame(2, $before['upgraded_connections']);
        self::assertSame(2, $before['awaiting_first_validation']);
        self::assertSame(0, $before['associated_connections']);
        self::assertSame(0, $before['users']);
        self::assertSame(['status' => 'ok'], $second->request('login', ['token' => 'fixture-a']));
        $after = $first->request('connection-count', ['diagnostics' => true]);
        self::assertSame(2, $after['connections']);
        self::assertSame(2, $after['tcp_connections']);
        self::assertSame(2, $after['upgraded_connections']);
        self::assertSame(1, $after['awaiting_first_validation']);
        self::assertSame(1, $after['associated_connections']);
        self::assertSame(1, $after['users']);
        self::assertSame(array_keys($before), array_keys($after));
        self::assertStringNotContainsString('fixture-a', json_encode($after, JSON_THROW_ON_ERROR));
    }

    /**
     * Real sockets have independent memberships, cleared on credential rotation and TCP close.
     * @return void
     */
    public function testChannelMembershipLifecycleWithRealPeers(): void {
        $first = $this->client();
        $second = $this->client();
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'],
            $first->request('channel-probe', ['operation' => 'join']));
        self::assertSame(['status' => 'ok'], $first->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'ok'], $second->request('login', ['token' => 'fixture-a2']));
        self::assertSame(['changed' => true, 'joined' => true, 'members' => 1],
            $first->request('channel-probe', ['operation' => 'join']));
        self::assertSame(['changed' => false, 'joined' => true, 'members' => 1],
            $first->request('channel-probe', ['operation' => 'join']));
        self::assertSame(['changed' => false, 'joined' => false, 'members' => 1],
            $second->request('channel-probe'));
        self::assertSame(['changed' => true, 'joined' => true, 'members' => 2],
            $second->request('channel-probe', ['operation' => 'join']));
        self::assertSame(['status' => 'ok'], $first->request('login', ['token' => 'fixture-a2']));
        self::assertSame(['changed' => false, 'joined' => false, 'members' => 1],
            $first->request('channel-probe'));
        $second->close();
        $deadline = microtime(true) + 2.0;
        do {
            $snapshot = $first->request('connection-count', ['diagnostics' => true]);
            if ($snapshot['connections'] === 1) {
                break;
            }
            usleep(100000);
        } while (microtime(true) < $deadline);
        self::assertSame(1, $snapshot['connections']);
        self::assertSame(0, $snapshot['channels']);
        self::assertSame(0, $snapshot['channel_memberships']);
    }

    /**
     * Timer-driven channel union delivers once, excluding expired credentials,
     * changed permissions and anonymous peers even if the registry is populated.
     * @return void
     */
    public function testProtectedChannelUnionWithRealPeers(): void {
        $expired = $this->client();
        $valid = $this->client();
        $admin = $this->client();
        $anonymous = $this->client();
        self::assertSame(['status' => 'ok'], $expired->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'ok'], $valid->request('login', ['token' => 'fixture-a2']));
        self::assertSame(['status' => 'ok'], $admin->request('login', ['token' => 'fixture-b']));
        foreach ([$expired, $valid, $admin] as $client) {
            self::assertTrue($client->request('channel-probe', ['operation' => 'authorized-join'])['changed']);
        }
        self::assertTrue($valid->request('channel-probe', ['operation' => 'authorized-extra'])['changed']);
        self::assertSame(['status' => 'ok'], $admin->request('channel-probe', ['operation' => 'push']));
        self::assertSame(['event' => 'channel'], $valid->receiveJson());
        self::assertSame(['event' => 'marker'], $valid->receiveJson());
        self::assertSame(['event' => 'marker'], $expired->receiveJson());
        self::assertSame(['event' => 'marker'], $admin->receiveJson());
        self::assertSame(['event' => 'marker'], $anonymous->receiveJson());
        self::assertFalse($admin->request('channel-probe', ['operation' => 'authorized-extra'])['changed']);
    }

    /**
     * Timer-driven detailed union reports denials and a single real accepted send.
     * @return void
     */
    public function testDetailedChannelUnionWithRealPeers(): void {
        $expired = $this->client();
        $valid = $this->client();
        $admin = $this->client();
        $anonymous = $this->client();
        self::assertSame(['status' => 'ok'], $expired->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'ok'], $valid->request('login', ['token' => 'fixture-a2']));
        self::assertSame(['status' => 'ok'], $admin->request('login', ['token' => 'fixture-b']));
        foreach ([$expired, $valid, $admin] as $client) {
            self::assertTrue($client->request('channel-probe', ['operation' => 'authorized-join'])['changed']);
        }
        self::assertTrue($valid->request('channel-probe', ['operation' => 'authorized-extra'])['changed']);
        self::assertSame(['status' => 'ok'], $admin->request('channel-probe', ['operation' => 'push-detailed']));
        self::assertSame(['event' => 'channel'], $valid->receiveJson());
        foreach ([$valid, $expired, $admin, $anonymous] as $client) {
            $marker = $client->receiveJson();
            self::assertSame('marker', $marker['event']);
            $expected = ['candidates' => 3, 'authorized' => 1, 'accepted' => 1, 'denied' => 2,
                'skipped' => 0, 'authenticationFailures' => 0, 'authorizationFailures' => 0,
                'transportFailures' => 0, 'authorizationAttemptFailures' => 0, 'unprocessed' => 0,
                'aborted' => false, 'abortReason' => null];
            $actual = $marker['result'];
            ksort($expected);
            ksort($actual);
            self::assertSame($expected, $actual);
        }
    }

    /**
     * Contextual timer sends have different audiences on the same overlapping channels.
     * No contextless legacy send can bypass the policy; metadata never reaches a peer.
     * @return void
     */
    public function testContextualChannelDistributionWithRealPeers(): void {
        $this->server = new LocalServer('contextual-channel');
        $first = $this->client();
        $second = $this->client();
        $anonymous = $this->client();
        self::assertSame(['status' => 'ok'], $first->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'ok'], $second->request('login', ['token' => 'fixture-b']));
        foreach ([$first, $second] as $client) {
            self::assertTrue($client->request('channel-probe', ['operation' => 'authorized-join'])['changed']);
            self::assertTrue($client->request('channel-probe', ['operation' => 'authorized-extra'])['changed']);
        }
        self::assertSame(['status' => 'ok'], $second->request('channel-probe', ['operation' => 'push-contextual']));
        self::assertSame(['event' => 'first'], $first->receiveJson());
        self::assertSame(['event' => 'second'], $second->receiveJson());
        foreach ([$first, $second, $anonymous] as $client) {
            $marker = $client->receiveJson();
            self::assertSame('context-marker', $marker['event']);
            self::assertSame(0, $marker['legacy']);
            self::assertSame('context_required', $marker['missing']['abortReason']);
            self::assertSame(0, $marker['missing']['candidates']);
            foreach (['first', 'second'] as $name) {
                $result = $marker[$name];
                self::assertSame([2, 1, 1, 1, false, 0, 0], [$result['candidates'], $result['authorized'],
                    $result['accepted'], $result['denied'], $result['aborted'], $result['authorizationFailures'], $result['unprocessed']]);
            }
            self::assertStringNotContainsString('private-fixture-context', json_encode($marker, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * A source registered before start dispatches events without an incoming push action.
     * @return void
     */
    public function testExternalSourceDispatchesToRealPeers(): void {
        $this->server = new LocalServer('external-events');
        $first = $this->client();
        $second = $this->client();
        $anonymous = $this->client();
        self::assertSame(['status' => 'ok'], $first->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'ok'], $second->request('login', ['token' => 'fixture-b']));
        self::assertTrue($first->request('channel-probe', ['operation' => 'authorized-join'])['changed']);
        self::assertTrue($second->request('channel-probe', ['operation' => 'authorized-join'])['changed']);
        self::assertSame(['event' => 'external-room'], $first->receiveJson());
        self::assertSame(['event' => 'external-user'], $first->receiveJson());
        self::assertSame(['event' => 'external-marker'], $first->receiveJson());
        self::assertSame(['event' => 'external-room'], $second->receiveJson());
        self::assertSame(['event' => 'external-marker'], $second->receiveJson());
        self::assertSame(['event' => 'external-marker'], $anonymous->receiveJson());
        self::assertSame(0, $first->request('connection-count', ['diagnostics' => true])['timers']);
    }

    /**
     * A producer outside the socket process publishes advisory events, revokes
     * a credential shared by two sockets, then stops the server. Reconnecting
     * with a valid credential requires new channel subscriptions.
     * @return void
     */
    public function testExternalProducerRevocationAndReconnectLifecycle(): void {
        $this->server = new LocalServer('external-scenario');
        $first = $this->client();
        $sameSession = $this->client();
        $otherSession = $this->client();
        $anotherUser = $this->client();
        $anonymous = $this->client();
        $ok = ['status' => 'ok'];
        $room = ['event' => 'room.updated'];
        $account = ['event' => 'account.updated'];
        $barrier = ['event' => 'external-barrier'];
        foreach ([$first, $sameSession] as $client) {
            self::assertSame($ok, $client->request('login', ['token' => 'fixture-a']));
            self::assertTrue($client->request('channel-probe', ['operation' => 'authorized-join'])['changed']);
        }
        self::assertTrue($first->request('channel-probe', ['operation' => 'authorized-extra'])['changed']);
        self::assertSame($ok, $otherSession->request('login', ['token' => 'fixture-a2']));
        self::assertTrue($otherSession->request('channel-probe', ['operation' => 'authorized-extra'])['changed']);
        self::assertSame($ok, $anotherUser->request('login', ['token' => 'fixture-b']));
        self::assertTrue($anotherUser->request('channel-probe', ['operation' => 'authorized-join'])['changed']);

        // The parent process, not an incoming WebSocket action, triggers the push.
        $this->server->publishExternalCommand('notify');
        foreach ([$first, $sameSession, $otherSession] as $client) {
            self::assertSame($room, $client->receiveJson());
            self::assertSame($account, $client->receiveJson());
            self::assertSame($barrier, $client->receiveJson());
        }
        self::assertSame($room, $anotherUser->receiveJson());
        self::assertSame($barrier, $anotherUser->receiveJson());
        self::assertSame($barrier, $anonymous->receiveJson());

        $this->server->publishExternalCommand('revoke-first');
        self::assertSame(1000, $first->receiveCloseCode());
        self::assertSame(1000, $sameSession->receiveCloseCode());
        foreach ([$otherSession, $anotherUser, $anonymous] as $client) {
            self::assertSame($barrier, $client->receiveJson());
        }
        $diagnostics = $anotherUser->request('connection-count', ['diagnostics' => true]);
        self::assertSame(3, $diagnostics['connections']);
        self::assertSame(2, $diagnostics['channel_memberships']);
        self::assertSame(2, $diagnostics['channels']);
        $events = array_values(array_filter($anotherUser->request('lifecycle-probe')['events'],
            static fn (array $event): bool => $event['reason'] === 'session_revoked'));
        self::assertSame(['user_disassociated', 'connection_closed', 'user_disassociated', 'connection_closed', 'session_revoked'],
            array_column($events, 'event'));

        $replacement = $this->client();
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'],
            $replacement->request('login', ['token' => 'fixture-a']));
        self::assertSame($ok, $replacement->request('login', ['token' => 'fixture-a2']));
        self::assertSame(['id' => 7, 'session' => 'second'], $replacement->request('session-probe'));
        self::assertFalse($replacement->request('channel-probe')['joined']);
        $this->server->publishExternalCommand('notify');
        self::assertSame($account, $replacement->receiveJson()); // No inherited room subscription.
        self::assertSame($barrier, $replacement->receiveJson());
        self::assertSame($room, $otherSession->receiveJson());
        self::assertSame($account, $otherSession->receiveJson());
        self::assertSame($barrier, $otherSession->receiveJson());
        self::assertSame($room, $anotherUser->receiveJson());
        self::assertSame($barrier, $anotherUser->receiveJson());
        self::assertSame($barrier, $anonymous->receiveJson());

        self::assertTrue($replacement->request('channel-probe', ['operation' => 'authorized-join'])['changed']);
        $this->server->publishExternalCommand('notify');
        foreach ([$otherSession, $replacement] as $client) {
            self::assertSame($room, $client->receiveJson());
            self::assertSame($account, $client->receiveJson());
            self::assertSame($barrier, $client->receiveJson());
        }
        self::assertSame($room, $anotherUser->receiveJson());
        self::assertSame($barrier, $anotherUser->receiveJson());
        self::assertSame($barrier, $anonymous->receiveJson());

        $this->server->publishExternalCommand('stop');
        foreach ([$otherSession, $replacement, $anotherUser, $anonymous] as $client) {
            self::assertSame(1000, $client->receiveCloseCode());
        }
        self::assertSame(0, $this->server->awaitExit(), $this->server->output());
        self::assertStringContainsString('FIXTURE_EXTERNAL_SOURCE_CLEARED', $this->server->output());
        self::assertStringContainsString('FIXTURE_STATE_CLEARED 1', $this->server->output());
        self::assertStringContainsString('FIXTURE_LOOP_EMPTY 1', $this->server->output());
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
     * Two real connections of the same user retain independently validated metadata.
     * @return void
     */
    public function testSameUserSessionsRemainIndependent(): void {
        $first = $this->client();
        $second = $this->client();
        self::assertSame(['status' => 'ok'], $first->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'ok'], $second->request('login', ['token' => 'fixture-a2']));
        self::assertSame(['id' => 7, 'session' => 'first'], $first->request('session-probe'));
        self::assertSame(['id' => 7, 'session' => 'second'], $second->request('session-probe'));
        self::assertSame(['id' => 7, 'session' => 'first'], $first->request('session-probe'));
        $second->close();
        self::assertSame(['id' => 7, 'session' => 'first'], $first->request('session-probe'));
    }

    /**
     * Proactive eviction closes only the targeted session, then the remaining
     * user sockets, without disconnecting the independent administrator.
     * @return void
     */
    public function testRevocationClosesOnlyTargetedRealSessions(): void {
        $first = $this->client();
        $sameSession = $this->client();
        $otherSession = $this->client();
        $admin = $this->client();
        self::assertSame(['status' => 'ok'], $first->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'ok'], $sameSession->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'ok'], $otherSession->request('login', ['token' => 'fixture-a2']));
        self::assertSame(['status' => 'ok'], $admin->request('login', ['token' => 'fixture-b']));
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'],
            $otherSession->request('revocation-probe', ['scope' => 'session']));
        self::assertSame(['revoked' => 2], $admin->request('revocation-probe', ['scope' => 'session']));
        self::assertSame(1000, $first->receiveCloseCode());
        self::assertSame(1000, $sameSession->receiveCloseCode());
        self::assertSame(['revoked' => 0], $admin->request('revocation-probe', ['scope' => 'session']));
        self::assertSame(['id' => 7, 'session' => 'second'], $otherSession->request('session-probe'));
        self::assertSame(['connections' => 2], $admin->request('connection-count'));
        self::assertSame(['revoked' => 1], $admin->request('revocation-probe', ['scope' => 'user']));
        self::assertSame(1000, $otherSession->receiveCloseCode());
        self::assertSame(['connections' => 1], $admin->request('connection-count'));
        $events = $admin->request('lifecycle-probe')['events'];
        $summaries = array_values(array_filter($events, static fn (array $event): bool =>
            in_array($event['event'], ['session_revoked', 'user_revoked'], true)));
        self::assertSame(['session_revoked', 'user_revoked'], array_column($summaries, 'event'));
        self::assertSame([7, 7], array_column($summaries, 'userId'));
        self::assertSame([1, 0], array_column($summaries, 'count'));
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
     * A timer sends protected events only to currently authorized recipients;
     * a final public marker proves the expired and anonymous sockets get none.
     * @return void
     */
    public function testOutboundPushSkipsExpiredAndAnonymousRealConnections(): void {
        $expired = $this->client();
        $valid = $this->client();
        $admin = $this->client();
        $anonymous = $this->client();
        self::assertSame(['status' => 'ok'], $expired->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'ok'], $valid->request('login', ['token' => 'fixture-a2']));
        self::assertSame(['status' => 'ok'], $admin->request('login', ['token' => 'fixture-b']));
        self::assertSame(['status' => 'ok'], $admin->request('outbound-probe'));
        self::assertSame(['event' => 'directed'], $valid->receiveJson());
        self::assertSame(['event' => 'protected'], $valid->receiveJson());
        self::assertSame(['event' => 'public'], $valid->receiveJson());
        self::assertSame(['event' => 'protected'], $admin->receiveJson());
        self::assertSame(['event' => 'public'], $admin->receiveJson());
        self::assertSame(['event' => 'public'], $expired->receiveJson());
        self::assertSame(['event' => 'public'], $anonymous->receiveJson());
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'], $expired->request('private-counter'));
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 3, 'userId' => 7],
            $valid->request('private-counter', ['number' => 3]));
    }

    /**
     * Returning from production start() cancels application-owned timers.
     * The fixture stops ReactPHP directly to exercise the fallback cleanup path.
     * @return void
     */
    public function testStartReturnCancelsApplicationTimers(): void {
        $client = $this->client();
        self::assertSame(['status' => 'ok'], $client->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'ok'], $client->request('timer-probe', ['stop' => true]));
        self::assertSame(0, $this->server->awaitExit(), $this->server->output());
        self::assertStringContainsString('FIXTURE_TIMERS_CLEARED', $this->server->output());
        self::assertStringContainsString('FIXTURE_LOOP_EMPTY 1', $this->server->output());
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
            if (count($events) >= 8) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::assertSame(['connection_opened', 'connection_opened', 'user_associated', 'user_authenticated',
            'user_associated', 'user_authenticated', 'user_disassociated', 'connection_closed'], array_column($events, 'event'));
        self::assertSame([null, null, 7, 7, 7, 7, 7, 7], array_column($events, 'userId'));
        self::assertSame([null, null, 1, 1, 2, 2, 1, 1], array_column($events, 'count'));
        self::assertSame(['open', 'open', 'association', 'authentication', 'association', 'authentication', 'transport_closed', 'transport_closed'], array_column($events, 'reason'));
        self::assertSame(array_fill(0, 8, null), array_column($events, 'context'));
        $firstId = $events[0]['connectionId'];
        $secondId = $events[1]['connectionId'];
        self::assertNotSame($firstId, $secondId);
        self::assertSame([$firstId, $secondId, $firstId, $firstId, $secondId, $secondId, $secondId, $secondId], array_column($events, 'connectionId'));
    }

    /**
     * Public stop closes authenticated and anonymous WebSockets and a TCP peer
     * that has not upgraded. All associated state and owned loop work is freed.
     * @return void
     */
    public function testPublicStopClosesAllPeersAndFreesLoop(): void {
        $first = $this->client();
        $second = $this->client();
        $raw = $this->server->connect();
        try {
            self::assertSame(['status' => 'ok'], $first->request('login', ['token' => 'fixture-a']));
            self::assertSame(['status' => 'ok'], $first->request('timer-probe', ['shutdown' => true]));
            self::assertSame(1000, $first->receiveCloseCode());
            self::assertSame(1000, $second->receiveCloseCode());
            self::assertSame('', fread($raw, 1));
            self::assertTrue(feof($raw));
            self::assertSame(0, $this->server->awaitExit(), $this->server->output());
            $output = $this->server->output();
            self::assertStringContainsString('FIXTURE_STOP_REQUESTED', $output);
            self::assertStringContainsString('FIXTURE_TIMERS_CLEARED', $output);
            self::assertStringContainsString('FIXTURE_STATE_CLEARED 1', $output);
            self::assertStringContainsString('FIXTURE_LOOP_EMPTY 1', $output);
            self::assertSame(1, preg_match('/^FIXTURE_SHUTDOWN_EVENTS (.+)$/m', $output, $matches));
            $events = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['user_disassociated', 'connection_closed', 'connection_closed'], array_column($events, 'event'));
            self::assertSame([7, 7, null], array_column($events, 'userId'));
            self::assertSame([0, 0, null], array_column($events, 'count'));
            self::assertSame([null, null, null], array_column($events, 'context'));
        } finally {
            fclose($raw);
        }
    }

    /**
     * A second start in the same child preserves actions and listeners, but not
     * the previous run's sessions, connections or application timers.
     * @return void
     */
    public function testServerRestartsInSameProcess(): void {
        $this->server = new LocalServer('restart');
        $first = $this->client();
        self::assertSame(['status' => 'ok'], $first->request('login', ['token' => 'fixture-a']));
        self::assertSame(['changed' => true, 'joined' => true, 'members' => 1],
            $first->request('channel-probe', ['operation' => 'join']));
        self::assertSame(['status' => 'ok'], $first->request('timer-probe', ['shutdown' => true]));
        self::assertSame(1000, $first->receiveCloseCode());
        $this->server->waitForRun(2);
        $second = $this->client();
        self::assertSame(['connections' => 1], $second->request('connection-count'));
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'], $second->request('private-counter'));
        self::assertSame(['status' => 'ok'], $second->request('login', ['token' => 'fixture-b']));
        self::assertSame(['changed' => false, 'joined' => false, 'members' => 0],
            $second->request('channel-probe'));
        $events = $second->request('lifecycle-probe')['events'];
        self::assertSame('user_authenticated', $events[array_key_last($events)]['event']);
        self::assertSame(8, $events[array_key_last($events)]['userId']);
        self::assertSame(['status' => 'ok'], $second->request('timer-probe', ['shutdown' => true]));
        self::assertSame(1000, $second->receiveCloseCode());
        self::assertSame(0, $this->server->awaitExit(), $this->server->output());
        self::assertStringContainsString('FIXTURE_LOOP_EMPTY 1', $this->server->output());
        self::assertStringContainsString('FIXTURE_LOOP_EMPTY 2', $this->server->output());
    }

    /**
     * A failed start cancels pending application timers and does not prevent
     * starting a new server in the same process.
     * @return void
     */
    public function testFailedStartAllowsRestart(): void {
        $this->server = new LocalServer('failed-start');
        $client = $this->client();
        self::assertStringContainsString('FIXTURE_START_FAILURE_CLEARED', $this->server->output());
        self::assertSame(['connections' => 1], $client->request('connection-count'));
        self::assertSame(['status' => 'ok'], $client->request('login', ['token' => 'fixture-a']));
        self::assertSame(['status' => 'ok'], $client->request('timer-probe', ['shutdown' => true]));
        self::assertSame(1000, $client->receiveCloseCode());
        self::assertSame(0, $this->server->awaitExit(), $this->server->output());
        self::assertStringContainsString('FIXTURE_LOOP_EMPTY 1', $this->server->output());
    }

    /**
     * SIGTERM requests orderly shutdown on platforms with pcntl support.
     * @return void
     */
    public function testSigtermStopsServer(): void {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('pcntl_signal') || !defined('SIGTERM')) {
            self::markTestSkipped('POSIX signals require pcntl.');
        }
        $client = $this->client();
        self::assertSame(['connections' => 1], $client->request('connection-count'));
        self::assertTrue($this->server->signal(SIGTERM));
        self::assertSame(1000, $client->receiveCloseCode());
        self::assertSame(0, $this->server->awaitExit(), $this->server->output());
        self::assertStringContainsString('FIXTURE_LOOP_EMPTY 1', $this->server->output());
    }

    /**
     * A validator exception is a rejected login, not a transport failure.
     * @return void
     */
    public function testValidatorExceptionDoesNotDisconnectClient(): void {
        $client = $this->client();
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'],
            $client->request('login', ['token' => 'fixture-throws']));
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'], $client->request('private-counter'));
        self::assertSame(['status' => 'ok'], $client->request('login', ['token' => 'fixture-a']));
        self::assertSame(['id' => 7, 'session' => 'first'], $client->request('session-probe'));
        self::assertStringNotContainsString('fixture-validator-private-error', $this->server->output());
    }

    /**
     * Ratchet sends genuine protocol pings and closes a peer that returns a wrong pong.
     * The removal is visible through the lifecycle API, and the token is not revoked.
     * @return void
     */
    public function testHeartbeatTimeoutClosesAndRemovesRealSocket(): void {
        $this->server = new LocalServer('heartbeat');
        $first = $this->client();
        self::assertSame(['status' => 'ok'], $first->request('login', ['token' => 'fixture-a']));
        $payload = $first->receivePing();
        $first->pong($payload . '-wrong');
        self::assertSame(1000, $first->receiveCloseCode());
        $next = $this->client();
        self::assertSame(['connections' => 1], $next->request('connection-count'));
        self::assertSame(['status' => 'ok'], $next->request('login', ['token' => 'fixture-a']));
        $events = array_values(array_filter($next->request('lifecycle-probe')['events'],
            static fn (array $event): bool => $event['reason'] === 'heartbeat_timeout'));
        self::assertSame(['user_disassociated', 'connection_closed'], array_column($events, 'event'));
        self::assertSame([7, 7], array_column($events, 'userId'));
        self::assertSame([0, 0], array_column($events, 'count'));
        self::assertSame([null, null], array_column($events, 'context'));
    }

    /**
     * Matching protocol pongs keep the connection live beyond the original deadline.
     * @return void
     */
    public function testMatchingPongsKeepRealSocketAlive(): void {
        $this->server = new LocalServer('heartbeat');
        $client = $this->client();
        $first = $client->receivePing();
        $client->pong($first);
        $second = $client->receivePing();
        self::assertNotSame($first, $second);
        $client->pong($second);
        $third = $client->receivePing();
        self::assertNotSame($second, $third);
        $client->pong($third);
        self::assertSame(['connections' => 1], $client->request('connection-count'));
        self::assertSame('fixture-ping', $client->ping('fixture-ping'));
    }

    /**
     * Orderly shutdown cancels a real outstanding heartbeat deadline and frees the loop.
     * @return void
     */
    public function testShutdownCancelsOutstandingHeartbeatDeadline(): void {
        $this->server = new LocalServer('heartbeat');
        $client = $this->client();
        self::assertSame(['status' => 'ok'], $client->request('login', ['token' => 'fixture-a']));
        $client->receivePing();
        self::assertSame(['status' => 'ok'], $client->request('timer-probe', ['shutdown' => true]));
        self::assertSame(1000, $client->receiveCloseCode());
        self::assertSame(0, $this->server->awaitExit(), $this->server->output());
        self::assertStringContainsString('FIXTURE_LOOP_EMPTY 1', $this->server->output());
    }

    /**
     * Allow the two configured web applications independently of the routing host.
     * Reject wrong scheme, host, port, opaque and ambiguous Origin headers.
     * @return void
     */
    public function testOriginAllowlistEnforcesSchemeHostAndPort(): void {
        $this->server = new LocalServer();
        foreach ([['http://void.example.test:8443'], ['https://void.example.test'],
            ['https://void.example.test:8444'], ['https://void.example.test.evil:8443'],
            ['https://other.example.test'], ['null'], [''], [],
            ['https://void.example.test:8443', 'https://admin.example.test'],
            ['https://void.example.test:8443, https://admin.example.test']] as $origins) {
            $this->assertOriginRejected($origins);
        }
        $first = $this->client();
        $second = new LocalClient($this->server, ['HTTPS://ADMIN.EXAMPLE.TEST:443']);
        $this->clients[] = $second;
        self::assertSame(['connections' => 2], $first->request('connection-count'));
        self::assertSame(['status' => 'ok'], $first->request('login', ['token' => 'fixture-a']));
        $events = $first->request('lifecycle-probe')['events'];
        self::assertSame(['connection_opened', 'connection_opened', 'user_associated', 'user_authenticated'], array_column($events, 'event'));
    }

    /**
     * An absent Origin is denied unless explicitly enabled, even if an allowlist exists.
     * @return void
     */
    public function testMissingOriginCanBeEnabledSeparately(): void {
        $this->server = new LocalServer('origin-missing');
        $this->assertOriginRejected(['null']);
        $this->assertOriginRejected(['']);
        $this->assertOriginRejected(['https://other.example.test']);
        $client = new LocalClient($this->server, []);
        $this->clients[] = $client;
        self::assertSame(['connections' => 1], $client->request('connection-count'));
    }

    /**
     * A wildcard allows valid web origins only and does not implicitly allow missing Origin.
     * @return void
     */
    public function testExplicitWildcardDoesNotAllowOpaqueOrMissingOrigin(): void {
        $this->server = new LocalServer('origin-wildcard');
        $this->assertOriginRejected([]);
        $this->assertOriginRejected(['null']);
        $this->assertOriginRejected(['https://other.example.test/path']);
        $client = new LocalClient($this->server, ['http://other.example.test:1234']);
        $this->clients[] = $client;
        self::assertSame(['connections' => 1], $client->request('connection-count'));
    }

    /**
     * No policy in configuration means no upgrade, not an unrestricted allowlist.
     * @return void
     */
    public function testUnconfiguredOriginsAreDenied(): void {
        $this->server = new LocalServer('origin-default');
        $this->assertOriginRejected(['https://void.example.test:8443']);
        $this->assertOriginRejected([]);
    }

    /**
     * Assert a real HTTP 403 before upgrade, without registering a WebSocket.
     * @param list<string> $origins Origin header values to send.
     * @return void
     */
    private function assertOriginRejected(array $origins): void {
        $stream = $this->server->connect();
        try {
            LocalClient::writeHandshake($stream, $this->server->port, origins: $origins);
            $status = fgets($stream, 1024);
            self::assertIsString($status, $this->server->output());
            self::assertMatchesRegularExpression('/^HTTP\/1\.[01] 403\b/', $status);
        } finally {
            fclose($stream);
        }
    }

    /**
     * A silent raw peer occupies TCP capacity but is removed on handshake timeout.
     * @return void
     */
    public function testTcpLimitAndHandshakeTimeoutWithRealPeers(): void {
        $this->server = new LocalServer('limit-tcp');
        $first = $this->server->connect();
        $second = $this->server->connect();
        try {
            self::assertSame('', fread($second, 1));
            self::assertTrue(feof($second));
            self::assertSame('', fread($first, 1));
            self::assertTrue(feof($first));
        } finally {
            fclose($second);
            fclose($first);
        }
        $client = $this->client();
        self::assertSame(['connections' => 1], $client->request('connection-count'));
    }

    /**
     * Anonymous capacity becomes available after successful login; the total
     * upgraded quota still applies independently.
     * @return void
     */
    public function testUpgradeQuotasWithRealPeers(): void {
        $this->server = new LocalServer('limit-upgrade');
        $first = $this->client();
        $this->assertUpgradeCapacityRejected();
        self::assertSame(['status' => 'ok'], $first->request('login', ['token' => 'fixture-a']));
        $second = $this->client();
        self::assertSame(['status' => 'ok'], $second->request('login', ['token' => 'fixture-b']));
        $this->assertUpgradeCapacityRejected();
        self::assertSame(['connections' => 2], $first->request('connection-count'));
        $events = $first->request('lifecycle-probe')['events'];
        self::assertSame(2, count(array_filter($events, static fn (array $event): bool => $event['event'] === 'connection_opened')));
        $second->close();
        $deadline = microtime(true) + 1.0;
        do {
            $count = $first->request('connection-count');
            if ($count === ['connections' => 1]) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::assertSame(['connections' => 1], $count);
        $third = $this->client();
        self::assertSame(['connections' => 2], $third->request('connection-count'));
    }

    /**
     * Only successful initial validation cancels the authentication timeout.
     * @return void
     */
    public function testAuthenticationTimeoutWithRealPeers(): void {
        $this->server = new LocalServer('limit-authentication');
        $first = $this->client();
        self::assertSame(['status' => 'ok'], $first->request('login', ['token' => 'fixture-a']));
        $second = $this->client();
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'], $second->request('login', ['token' => 'invalid']));
        self::assertSame(1000, $second->receiveCloseCode());
        self::assertSame(['connections' => 1], $first->request('connection-count'));
        $events = $first->request('lifecycle-probe')['events'];
        $expired = array_values(array_filter($events, static fn (array $event): bool => $event['reason'] === 'authentication_timeout'));
        self::assertSame(['connection_closed'], array_column($expired, 'event'));
    }

    /**
     * Accept exactly the configured payload size, then reject a larger frame.
     * @return void
     */
    public function testMessageSizeBoundaryWithRealPeers(): void {
        $this->server = new LocalServer('inbound-size');
        $first = $this->client();
        $second = $this->client();
        $payload = str_pad('{"action":"counter","data":{}}', 256, ' ');
        self::assertSame('ok', $first->rawRequest($payload)['status']);
        $first->sendFrame(1, $payload . ' ');
        self::assertSame(1009, $first->receiveCloseCode());
        self::assertSame(['connections' => 1], $second->request('connection-count'));
        self::assertSame('ok', $second->request('counter')['status']);
    }

    /**
     * A native size guard rejects declared lengths before the full payload arrives.
     * @return void
     */
    public function testDeclaredOversizedFrameDoesNotWaitForBody(): void {
        $this->server = new LocalServer('inbound-size');
        $client = $this->client();
        // RFC6455 0.3.1 requires a small amount of data beyond the extended header.
        $client->sendPartialFrame(70000, str_repeat('x', 140));
        self::assertSame(1009, $client->receiveCloseCode());
        self::assertSame(['connections' => 1], $this->client()->request('connection-count'));
    }

    /**
     * Interleaved legal control frames do not count as data; cumulative fragments do.
     * @return void
     */
    public function testFragmentedMessageSizeWithInterleavedPing(): void {
        $this->server = new LocalServer('inbound-size');
        $client = $this->client();
        $payload = str_pad('{"action":"counter","data":{}}', 256, ' ');
        $client->sendFrame(1, $payload, false);
        self::assertSame(str_repeat('p', 125), $client->ping(str_repeat('p', 125)));
        $client->sendFrame(0, '', true);
        self::assertSame('ok', $client->receiveJson()['status']);
        $client->sendFrames([[1, substr($payload, 0, 128), false], [0, substr($payload, 128) . ' ', true]]);
        self::assertSame(1009, $client->receiveCloseCode());
    }

    /**
     * Count messages before dispatch, including malformed JSON, and stop processing
     * any remaining messages in the same transport chunk after a rate rejection.
     * @return void
     */
    public function testMessageRateLimitsOnlyOffendingRealPeer(): void {
        $this->server = new LocalServer('inbound-rate');
        $first = $this->client();
        $second = $this->client();
        $first->sendFrames(array_fill(0, 5, [1, '{', true]));
        for ($i = 0; $i < 3; $i++) {
            self::assertSame(['status' => 'error', 'error' => 'invalid_json'], $first->receiveJson());
        }
        self::assertSame(1008, $first->receiveCloseCode());
        self::assertSame(['status' => 'ok'], $second->request('login', ['token' => 'fixture-b']));
        self::assertSame(['connections' => 1], $second->request('connection-count'));
        $events = array_values(array_filter($second->request('lifecycle-probe')['events'],
            static fn (array $event): bool => $event['reason'] === 'message_rate_limit'));
        self::assertSame(['connection_closed'], array_column($events, 'event'));
    }

    /**
     * A burst of control frames also consumes capacity, even without JSON messages.
     * @return void
     */
    public function testControlFrameRateWithRealPeer(): void {
        $this->server = new LocalServer('inbound-frame-rate');
        $client = $this->client();
        $client->sendFrames([[10, 'a', true], [10, 'b', true], [10, 'c', true], [10, 'd', true]]);
        self::assertSame(1008, $client->receiveCloseCode());
        self::assertSame('ok', $this->client()->request('counter')['status']);
    }

    /**
     * Repeated empty continuation frames cannot grow native message storage without bound.
     * @return void
     */
    public function testEmptyFragmentLimitWithRealPeer(): void {
        $this->server = new LocalServer('inbound-fragments');
        $client = $this->client();
        $client->sendFrames([[1, '', false], [0, '', false], [0, '', false], [0, '', true]]);
        self::assertSame(1008, $client->receiveCloseCode());
        self::assertSame('ok', $this->client()->request('counter')['status']);
    }

    /**
     * Verify rejection before a WebSocket upgrade is registered.
     * @return void
     */
    private function assertUpgradeCapacityRejected(): void {
        $stream = $this->server->connect();
        try {
            LocalClient::writeHandshake($stream, $this->server->port);
            $status = fgets($stream, 1024);
            self::assertIsString($status, $this->server->output());
            self::assertMatchesRegularExpression('/^HTTP\/1\.[01] 503\b/', $status);
        } finally {
            fclose($stream);
        }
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
