<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use InvalidArgumentException;
use RuntimeException;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;

/** Protected channel authorization and delivery regression tests. */
final class OWebsocketChannelAuthorizationTest extends WebsocketTestCase {
    /**
     * Missing policies deny protected joins and sends, including trusted memberships.
     * @return void
     */
    public function testMissingPolicyDeniesProtectedOperations(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'secret');
        $calls = 0;
        OWebsocket::setValidateMethod(static function () use (&$calls): array { $calls++; return ['id' => 7]; });
        self::assertFalse(OWebsocket::joinAuthorizedChannel('room:12'));
        self::assertTrue(OWebsocket::joinChannel('room:12'));
        self::assertSame(0, OWebsocket::sendToChannel('room:12', '{}'));
        self::assertSame(0, $calls);
        self::assertSame([], $socket->messages);
    }

    /**
     * Authorization receives fresh local claims without token or implicit context.
     * @return void
     */
    public function testAuthorizedJoinUsesFreshClaimsAndPreservesContext(): void {
        $this->connect(1);
        OWebsocket::setUserData(7, 'secret', ['old' => true]);
        $this->connect(2);
        $observed = [];
        OWebsocket::setValidateMethod(static fn (): array => ['id' => 7, 'token' => 'hidden', 'role' => 'member']);
        OWebsocket::setChannelAuthorizer(static function ($channel, $id, $claims) use (&$observed): bool {
            $observed[] = [$channel, $id, $claims, OWebsocket::getCurrentConnectionId()];
            return $channel === 'room:12';
        });
        self::assertFalse(OWebsocket::joinAuthorizedChannel('room:25', 1));
        self::assertTrue(OWebsocket::joinAuthorizedChannel('room:12', 1));
        self::assertFalse(OWebsocket::joinAuthorizedChannel('room:12', 1));
        self::assertFalse(OWebsocket::joinAuthorizedChannel('room:12', 2));
        self::assertSame([['room:25', 7, ['role' => 'member'], null], ['room:12', 7, ['role' => 'member'], null]], $observed);
        self::assertSame([1], OWebsocket::getChannelConnections('room:12'));
        self::assertSame(2, OWebsocket::getCurrentConnectionId());
    }

    /**
     * Union semantics validate once per socket and authorize only selected memberships.
     * @return void
     */
    public function testUnionDeduplicatesConnectionsNotUsers(): void {
        $one = $this->connect(1);
        OWebsocket::setUserData(7, 'a');
        OWebsocket::joinChannel('room:12');
        OWebsocket::joinChannel('room:25');
        $two = $this->connect(2);
        OWebsocket::setUserData(7, 'b');
        OWebsocket::joinChannel('room:25');
        $three = $this->connect(3);
        OWebsocket::setUserData(8, 'c');
        OWebsocket::joinChannel('room:12');
        $anonymous = $this->connect(4);
        OWebsocket::joinChannel('room:25');
        $calls = [];
        OWebsocket::setValidateMethod(static function ($token) use (&$calls): array {
            $calls[] = $token;
            return ['id' => $token === 'c' ? 8 : 7, 'session' => $token === 'a' ? 'first' : 'other'];
        });
        OWebsocket::setChannelAuthorizer(static fn ($channel, $id, $claims): bool => $channel === 'room:25' && $id === 7);
        self::assertSame(2, OWebsocket::sendToChannels(['room:12', 'room:25', 'room:25'], '{}'));
        self::assertSame(['a', 'c', 'b'], $calls);
        self::assertSame(['{}'], $one->messages);
        self::assertSame(['{}'], $two->messages);
        self::assertSame([], $three->messages);
        self::assertSame([], $anonymous->messages);
        self::assertSame(4, OWebsocket::getCurrentConnectionId());
    }

    /**
     * Permission or credential expiry suppresses pushes without removing subscriptions.
     * @return void
     */
    public function testEveryPushRevalidatesCredentialsAndPolicy(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'secret');
        $valid = true;
        $allowed = true;
        OWebsocket::setValidateMethod(static function () use (&$valid): ?array { return $valid ? ['id' => 7] : null; });
        OWebsocket::setChannelAuthorizer(static function () use (&$allowed): bool { return $allowed; });
        self::assertTrue(OWebsocket::joinAuthorizedChannel('room:12'));
        self::assertSame(1, OWebsocket::sendToChannel('room:12', '{}'));
        $allowed = false;
        self::assertSame(0, OWebsocket::sendToChannel('room:12', '{}'));
        $allowed = true;
        $valid = false;
        self::assertSame(0, OWebsocket::sendToChannel('room:12', '{}'));
        self::assertSame(['{}'], $socket->messages);
        self::assertSame([1], OWebsocket::getChannelConnections('room:12'));
        self::assertSame(0, $socket->closeCalls);
    }

    /**
     * Exceptions and truthy non-booleans fail closed; other recipients still receive.
     * @return void
     */
    public function testPolicyErrorsAreIsolatedAndSanitized(): void {
        $sockets = [];
        foreach ([1, 2, 3] as $id) {
            $sockets[$id] = $this->connect($id);
            OWebsocket::setUserData($id, (string) $id);
            OWebsocket::joinChannel('room:12');
        }
        OWebsocket::setValidateMethod(static fn ($token): array => ['id' => (int) $token]);
        OWebsocket::setChannelAuthorizer(static fn ($channel, $id): mixed => match ($id) {
            1 => throw new RuntimeException('private-policy-details'), 2 => 1, default => true,
        });
        self::assertSame(1, OWebsocket::sendToChannel('room:12', '{}'));
        self::assertSame([], $sockets[1]->messages);
        self::assertSame([], $sockets[2]->messages);
        self::assertSame(['{}'], $sockets[3]->messages);
        self::assertSame('channel_authorizer_failed', $this->logs[0]['event']);
        self::assertStringNotContainsString('private-policy-details', json_encode($this->logs, JSON_THROW_ON_ERROR));
    }

    /**
     * New membership lifetimes and sockets are not part of a pending batch.
     * @return void
     */
    public function testLeaveRejoinAndNewMembersAreNotInPendingBatch(): void {
        $one = $this->connect(1);
        OWebsocket::setUserData(7, 'a');
        OWebsocket::joinChannel('room:12');
        $two = $this->connect(2);
        OWebsocket::setUserData(7, 'b');
        OWebsocket::joinChannel('room:12');
        $three = $this->connect(3);
        OWebsocket::setUserData(7, 'c');
        OWebsocket::setValidateMethod(static function ($token): array {
            if ($token === 'a') {
                OWebsocket::leaveChannel('room:12', 2);
                OWebsocket::joinChannel('room:12', 2);
                OWebsocket::joinChannel('room:12', 3);
            }
            return ['id' => 7];
        });
        OWebsocket::setChannelAuthorizer(static fn (): bool => true);
        self::assertSame(1, OWebsocket::sendToChannel('room:12', '{}'));
        self::assertSame(['{}'], $one->messages);
        self::assertSame([], $two->messages);
        self::assertSame([], $three->messages);
    }

    /**
     * A policy changing membership or revoking a socket cannot authorize stale data.
     * @return void
     */
    public function testPolicyMutationInvalidatesJoinAndDelivery(): void {
        $one = $this->connect(1);
        OWebsocket::setUserData(7, 'a');
        OWebsocket::joinChannel('room:12');
        OWebsocket::setValidateMethod(static fn (): array => ['id' => 7]);
        OWebsocket::setChannelAuthorizer(static function (): bool {
            OWebsocket::leaveChannel('room:12', 1);
            OWebsocket::joinChannel('room:12', 1);
            return true;
        });
        self::assertSame(0, OWebsocket::sendToChannel('room:12', '{}'));
        self::assertSame([], $one->messages);
        OWebsocket::setChannelAuthorizer(static function (): bool { OWebsocket::revokeConnection(1); return true; });
        self::assertFalse(OWebsocket::joinAuthorizedChannel('room:25'));
        self::assertSame([], OWebsocket::getChannelConnections('room:25'));
        self::assertNull(OWebsocket::getCurrentConnectionId());
    }

    /**
     * Recursive authorization is denied and replacing a policy invalidates its result.
     * @return void
     */
    public function testRecursiveAndReplacedPoliciesFailClosed(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'a');
        OWebsocket::joinChannel('room:12');
        OWebsocket::setValidateMethod(static fn (): array => ['id' => 7]);
        $recursive = [];
        OWebsocket::setChannelAuthorizer(static function () use (&$recursive): bool {
            $recursive[] = OWebsocket::sendToChannel('room:12', '{}');
            $recursive[] = OWebsocket::joinAuthorizedChannel('room:25', 1);
            OWebsocket::setChannelAuthorizer(static fn (): bool => true);
            return true;
        });
        self::assertSame(0, OWebsocket::sendToChannel('room:12', '{}'));
        self::assertSame([0, false], $recursive);
        self::assertSame([], $socket->messages);
        self::assertSame(1, OWebsocket::sendToChannel('room:12', '{}'));
    }

    /**
     * Transport failure is isolated, removed and excluded from the delivery count.
     * @return void
     */
    public function testTransportFailureDoesNotAbortChannelDelivery(): void {
        $one = $this->connect(1);
        OWebsocket::setUserData(7, 'a');
        OWebsocket::joinChannel('room:12');
        $two = $this->connect(2);
        OWebsocket::setUserData(7, 'b');
        OWebsocket::joinChannel('room:12');
        $one->onSend = static function (): void { throw new RuntimeException('private-transport'); };
        OWebsocket::setValidateMethod(static fn (): array => ['id' => 7]);
        OWebsocket::setChannelAuthorizer(static fn (): bool => true);
        OWebsocket::setCurrentConnectionId(null);
        self::assertSame(1, OWebsocket::sendToChannel('room:12', '{}'));
        self::assertSame([2], OWebsocket::getChannelConnections('room:12'));
        self::assertSame(1, $one->closeCalls);
        self::assertSame(['{}'], $two->messages);
        self::assertNull(OWebsocket::getCurrentConnectionId());
    }

    /**
     * All names are validated before delivery; invalid JSON never authorizes.
     * @return void
     */
    public function testInvalidInputsDoNotTriggerCallbacks(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'a');
        OWebsocket::joinChannel('room:12');
        $calls = 0;
        OWebsocket::setValidateMethod(static function () use (&$calls): array { $calls++; return ['id' => 7]; });
        OWebsocket::setChannelAuthorizer(static fn (): bool => true);
        foreach ([['room:12', 'bad name'], ['room:12', 1], ['room' => 'room:12']] as $channels) {
            try {
                OWebsocket::sendToChannels($channels, '{}');
                self::fail('Invalid channels accepted.');
            } catch (InvalidArgumentException) {
                self::assertSame(0, $calls);
            }
        }
        self::assertSame(0, OWebsocket::sendToChannel('room:12', '{'));
        self::assertSame(0, OWebsocket::sendToChannels([], '{}'));
        self::assertSame(0, $calls);
        self::assertSame([], $socket->messages);
    }
}
