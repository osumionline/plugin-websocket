<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\OWebsocketHandler;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleEvent as Event;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleNotification as Notification;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\MemoryConnection;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\ResponseMutationComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use RuntimeException;

/** Protected outbound delivery must use fresh, connection-local authorization. */
final class OWebsocketOutboundTest extends WebsocketTestCase {
    /**
     * Create a socket associated with a synthetic user and credential.
     * @param int $connection_id Resource identifier.
     * @param int $user_id User identifier.
     * @param string $token Synthetic credential.
     * @return MemoryConnection Registered socket.
     */
    private function session(int $connection_id, int $user_id, string $token): MemoryConnection {
        $socket = $this->connect($connection_id);
        OWebsocket::setUserData($user_id, $token);
        return $socket;
    }

    /**
     * Directed sends check each sibling credential, but never unrelated users.
     * They run without implicit context and restore the calling connection.
     * @return void
     */
    public function testDirectedSendValidatesEachTargetWithoutChangingContext(): void {
        $valid = $this->session(1, 7, 'valid');
        $expired = $this->session(2, 7, 'expired');
        $other = $this->session(3, 8, 'other');
        $calls = [];
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls): ?array {
            $calls[] = [$token, OWebsocket::getCurrentConnectionId()];
            return $token === 'valid' ? ['id' => 7, 'role' => 'player'] : null;
        });
        OWebsocket::sendToUser('7', '{}');
        self::assertSame([['valid', null], ['expired', null]], $calls);
        self::assertSame(['{}'], $valid->messages);
        self::assertSame([], $expired->messages);
        self::assertSame([], $other->messages);
        self::assertSame(0, $expired->closeCalls);
        self::assertSame(3, OWebsocket::getCurrentConnectionId());
        OWebsocket::setCurrentConnectionId(1);
        self::assertSame('player', OWebsocket::getUserData()['role']);
    }

    /**
     * Every protected push uses fresh validation, including a formerly valid session.
     * Replaces the legacy broadcast-with-revoked-token characterization.
     * @return void
     */
    public function testAuthenticatedBroadcastChecksRevocationWithoutCache(): void {
        $first = $this->session(1, 7, 'a');
        $second = $this->session(2, 7, 'b');
        $anonymous = $this->connect(3);
        $valid = true;
        $calls = [];
        OWebsocket::setValidateMethod(static function (string $token) use (&$valid, &$calls): ?array {
            $calls[] = $token;
            return ($token === 'a' && $valid) || $token === 'b' ? ['id' => 7] : null;
        });
        OWebsocket::broadcastAuthenticated('{"first":true}');
        $valid = false;
        OWebsocket::broadcastAuthenticated('{"second":true}');
        self::assertSame(['a', 'b', 'a', 'b'], $calls);
        self::assertSame(['{"first":true}'], $first->messages);
        self::assertSame(['{"first":true}', '{"second":true}'], $second->messages);
        self::assertSame([], $anonymous->messages);
        self::assertSame(0, $first->closeCalls);
    }

    /**
     * Protected sends deny by default, while explicitly public messages still work.
     * @return void
     */
    public function testMissingValidatorDeniesProtectedButAllowsPublicSends(): void {
        $anonymous = $this->connect(1);
        $associated = $this->session(2, 7, 'unvalidated');
        OWebsocket::sendToUser(7, '{"private":true}');
        OWebsocket::broadcastAuthenticated('{"private":true}');
        self::assertFalse(OWebsocket::sendAuthenticated('{"private":true}'));
        OWebsocket::send('{"reply":true}');
        OWebsocket::broadcast('{"public":true}');
        self::assertSame(['{"public":true}'], $anonymous->messages);
        self::assertSame(['{"reply":true}', '{"public":true}'], $associated->messages);
    }

    /**
     * Invalid JSON, absent recipients and empty credentials do not trigger validation.
     * @return void
     */
    public function testInvalidPayloadAndBlankCredentialsDoNotValidate(): void {
        $blank = $this->session(1, 7, '   ');
        $valid = $this->session(2, 8, 'valid');
        $calls = 0;
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls): array {
            $calls++;
            return ['id' => 8];
        });
        OWebsocket::sendToUser(8, 'bad');
        OWebsocket::broadcastAuthenticated('bad');
        self::assertFalse(OWebsocket::sendAuthenticated('bad'));
        OWebsocket::sendToUser(999, '{}');
        OWebsocket::sendToUser(7, '{}');
        OWebsocket::setCurrentConnectionId(1);
        self::assertFalse(OWebsocket::sendAuthenticated('{}'));
        OWebsocket::setCurrentConnectionId(null);
        self::assertFalse(OWebsocket::sendAuthenticated('{}'));
        self::assertSame(0, $calls);
        self::assertSame([], $blank->messages);
        self::assertSame([], $valid->messages);
    }

    /**
     * A validator failure or wrong identity excludes only the affected recipient.
     * @return void
     */
    public function testBadValidatorResultsDoNotInterruptOtherRecipients(): void {
        $throws = $this->session(1, 7, 'throws');
        $wrong = $this->session(2, 7, 'wrong');
        $valid = $this->session(3, 7, 'valid');
        OWebsocket::setValidateMethod(static fn (string $token): ?array => match ($token) {
            'throws' => throw new RuntimeException('fixture-private-validator'),
            'wrong' => ['id' => 8],
            'valid' => ['id' => '7'],
            default => null,
        });
        OWebsocket::sendToUser(7, '{}');
        self::assertSame([], $throws->messages);
        self::assertSame([], $wrong->messages);
        self::assertSame(['{}'], $valid->messages);
        self::assertSame([0, 0, 0], [$throws->closeCalls, $wrong->closeCalls, $valid->closeCalls]);
        OWebsocket::setCurrentConnectionId(2);
        self::assertSame(7, OWebsocket::getUserData()['id']);
    }

    /**
     * The current-connection protected API validates once per explicit send.
     * @return void
     */
    public function testSendAuthenticatedRevalidatesCurrentConnection(): void {
        $socket = $this->session(1, 7, 'valid');
        $calls = 0;
        $valid = true;
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls, &$valid): ?array {
            $calls++;
            return $valid ? ['id' => 7] : null;
        });
        self::assertTrue(OWebsocket::sendAuthenticated('{}'));
        $valid = false;
        self::assertFalse(OWebsocket::sendAuthenticated('{"denied":true}'));
        self::assertSame(2, $calls);
        self::assertSame(['{}'], $socket->messages);
        self::assertSame(1, OWebsocket::getCurrentConnectionId());
    }

    /**
     * Revocation of the recipient inside its validator denies the pending send.
     * @return void
     */
    public function testRevocationDuringValidationPreventsDelivery(): void {
        $old = $this->session(1, 7, 'old');
        $other = $this->session(2, 7, 'other');
        OWebsocket::setValidateMethod(static function (string $token): array {
            if ($token === 'old') {
                OWebsocket::revokeConnection(1);
            }
            return ['id' => 7];
        });
        OWebsocket::sendToUser(7, '{}');
        self::assertSame([], $old->messages);
        self::assertSame(1, $old->closeCalls);
        self::assertSame(['{}'], $other->messages);
        self::assertSame(2, OWebsocket::getCurrentConnectionId());
    }

    /**
     * A replacement socket must not inherit an older socket's authorization.
     * @return void
     */
    public function testReplacementSocketDoesNotReceivePendingPush(): void {
        $old = $this->session(1, 7, 'old');
        $replacement = new MemoryConnection(1);
        OWebsocket::setValidateMethod(static function (string $token) use ($old, $replacement): array {
            (new OWebsocketHandler())->onClose($old);
            OWebsocket::addConnection($replacement);
            OWebsocket::setCurrentConnectionId(1);
            OWebsocket::setUserData(7, $token);
            return ['id' => 7];
        });
        OWebsocket::broadcastAuthenticated('{}');
        self::assertSame([], $old->messages);
        self::assertSame([], $replacement->messages);
        self::assertNull(OWebsocket::getCurrentConnectionId());
    }

    /**
     * The original batch excludes recipients reassociated by an earlier validator.
     * Even a change back to the original token cannot reuse the old revision.
     * @return void
     */
    public function testBatchSkipsChangedRecipientRevisions(): void {
        $first = $this->session(1, 7, 'first');
        $changed = $this->session(2, 7, 'second');
        $other = $this->session(3, 7, 'third');
        $calls = [];
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls): array {
            $calls[] = $token;
            if ($token === 'first') {
                OWebsocket::setCurrentConnectionId(2);
                OWebsocket::setUserData(8, 'different');
                OWebsocket::setUserData(7, 'second');
            }
            return ['id' => 7];
        });
        OWebsocket::sendToUser(7, '{}');
        self::assertSame(['first', 'third'], $calls);
        self::assertSame(['{}'], $first->messages);
        self::assertSame([], $changed->messages);
        self::assertSame(['{}'], $other->messages);
        self::assertSame(3, OWebsocket::getCurrentConnectionId());
    }

    /**
     * One throwing send is cleaned up and logged without exposing its contents.
     * Later recipients still receive the protected push.
     * @return void
     */
    public function testTransportFailureDoesNotInterruptProtectedDelivery(): void {
        $failed = $this->session(1, 7, 'valid');
        $survivor = $this->session(2, 7, 'valid');
        OWebsocket::setValidateMethod(static fn (string $token): array => ['id' => 7]);
        $failed->onSend = static function (): never { throw new \Error('fixture-secret-send'); };
        $failed->onClose = static function () use ($failed): void {
            (new OWebsocketHandler())->onClose($failed);
        };
        $events = [];
        OWebsocket::on(Event::ConnectionError, static function (Notification $event) use (&$events): void {
            $events[] = [$event->connection_id, $event->reason, OWebsocket::getCurrentConnectionId()];
        });
        OWebsocket::setLogger(null); // Exercise the real default sink in an isolated file.
        $log = tempnam(sys_get_temp_dir(), 'ws-outbound-');
        self::assertIsString($log);
        $previousLog = ini_get('error_log');
        ini_set('error_log', $log);
        try {
            OWebsocket::sendToUser(7, '{"private":"fixture-secret-payload"}');
            self::assertSame([], $failed->messages);
            self::assertSame(['{"private":"fixture-secret-payload"}'], $survivor->messages);
            self::assertSame(1, $failed->closeCalls);
            self::assertSame([[1, 'transport_error', null]], $events);
            self::assertSame(2, OWebsocket::getCurrentConnectionId());
            $contents = (string) file_get_contents($log);
            self::assertStringContainsString('Transport send failed.', $contents);
            self::assertStringNotContainsString('fixture-secret', $contents);
        } finally {
            ini_set('error_log', (string) $previousLog);
            unlink($log);
        }
    }

    /**
     * Even a public broadcast must not use a socket removed by an earlier send.
     * @return void
     */
    public function testPublicBroadcastSkipsStaleSocketsAndSurvivesFailure(): void {
        $first = $this->connect(1);
        $old = $this->connect(2);
        $last = $this->connect(3);
        $new = new MemoryConnection(2);
        $first->onSend = static function () use ($old, $new): never {
            (new OWebsocketHandler())->onClose($old);
            OWebsocket::addConnection($new);
            throw new RuntimeException('fixture-send-failure');
        };
        OWebsocket::broadcast('{}');
        self::assertSame([], $old->messages);
        self::assertSame([], $new->messages);
        self::assertSame(['{}'], $last->messages);
        self::assertSame(1, $first->closeCalls);
        self::assertSame(3, OWebsocket::getCurrentConnectionId());
    }

    /**
     * The synchronous protected response uses the validated association only.
     * A token/identity change during rendering discards that response.
     * @return void
     */
    public function testProtectedReplyDoesNotSurviveAssociationChange(): void {
        $socket = $this->session(1, 7, 'valid');
        $calls = 0;
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls): array {
            $calls++;
            return ['id' => 7];
        });
        OWebsocketAction::register('guarded', ResponseMutationComponent::class, true);
        try {
            ResponseMutationComponent::$mutation = null;
            OWebsocket::handleMessage('{"action":"guarded","data":{}}');
            self::assertSame(['{"private":true}'], $socket->messages);
            ResponseMutationComponent::$mutation = static function (): void {
                OWebsocket::setUserData(8, 'different');
            };
            OWebsocket::handleMessage('{"action":"guarded","data":{}}');
            self::assertSame(['{"private":true}'], $socket->messages);
            self::assertSame(2, $calls);
        } finally {
            ResponseMutationComponent::$mutation = null;
        }
    }

    /**
     * A public or protected action cannot send its return value to a different socket.
     * @return void
     */
    public function testReplyCannotReachAnotherOrReplacementSocket(): void {
        $first = $this->session(1, 7, 'valid');
        $other = $this->connect(2);
        $replacement = new MemoryConnection(1);
        OWebsocket::setValidateMethod(static fn (string $token): array => ['id' => 7]);
        OWebsocketAction::register('public', ResponseMutationComponent::class);
        OWebsocketAction::register('guarded', ResponseMutationComponent::class, true);
        try {
            ResponseMutationComponent::$mutation = static function (): void {
                OWebsocket::setCurrentConnectionId(2);
            };
            OWebsocket::setCurrentConnectionId(1);
            OWebsocket::handleMessage('{"action":"public","data":{}}');
            self::assertSame([], $other->messages);
            ResponseMutationComponent::$mutation = static function () use ($first, $replacement): void {
                (new OWebsocketHandler())->onClose($first);
                OWebsocket::addConnection($replacement);
                OWebsocket::setCurrentConnectionId(1);
                OWebsocket::setUserData(7, 'valid');
            };
            OWebsocket::setCurrentConnectionId(1);
            OWebsocket::handleMessage('{"action":"guarded","data":{}}');
            self::assertSame([], $first->messages);
            self::assertSame([], $replacement->messages);
        } finally {
            ResponseMutationComponent::$mutation = null;
        }
    }
}
