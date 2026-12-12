<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use InvalidArgumentException;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketDeliveryAbortReason as Abort;
use Osumi\OsumiFramework\Plugins\OWebsocketDeliveryResult as Result;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\MemoryConnection;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use ReflectionProperty;
use RuntimeException;

/** Aggregate results must preserve fail-closed delivery and legacy semantics. */
final class OWebsocketDeliveryResultTest extends WebsocketTestCase {
    /**
     * Register a fixture member with optional credentials and selected memberships.
     * @param int $id Socket and associated user identifier.
     * @param string|null $token Credential, or null for an anonymous member.
     * @param list<string> $channels Original memberships.
     * @return MemoryConnection Fixture socket.
     */
    private function member(int $id, ?string $token, array $channels = ['room:a']): MemoryConnection {
        $socket = $this->connect($id);
        if ($token !== null) {
            OWebsocket::setUserData($id, $token);
        }
        foreach ($channels as $channel) {
            self::assertTrue(OWebsocket::joinChannel($channel));
        }
        return $socket;
    }

    /**
     * Install synthetic allow policies for fixture credentials equal to the user ID.
     * @return void
     */
    private function allow(): void {
        OWebsocket::setValidateMethod(static fn (string $token): array => ['id' => (int) $token]);
        OWebsocket::setChannelAuthorizer(static fn (): bool => true);
    }

    /**
     * Verify the terminal partition, authorization count and abort contract.
     * @param Result $result Distribution report.
     * @param int $candidates Expected unique original members.
     * @param int $accepted Expected send completions.
     * @param int $denied Expected ordinary denials.
     * @param int $skipped Expected stale snapshots.
     * @param int $authentication Expected credential failures.
     * @param int $authorization Expected terminal policy failures.
     * @param int $transport Expected send exceptions.
     * @param int $attempts Expected policy invocation failures.
     * @param int $unprocessed Expected members left unprocessed.
     * @param Abort|null $abort Expected batch interruption.
     * @return void
     */
    private function check(Result $result, int $candidates, int $accepted = 0, int $denied = 0,
        int $skipped = 0, int $authentication = 0, int $authorization = 0, int $transport = 0,
        int $attempts = 0, int $unprocessed = 0, ?Abort $abort = null): void {
        self::assertSame([$candidates, $accepted, $denied, $skipped, $authentication, $authorization,
            $transport, $attempts, $unprocessed, $abort !== null, $abort, $accepted + $transport],
            [$result->candidates, $result->accepted, $result->denied, $result->skipped,
                $result->authenticationFailures, $result->authorizationFailures, $result->transportFailures,
                $result->authorizationAttemptFailures, $result->unprocessed, $result->aborted,
                $result->abortReason, $result->authorized]);
        self::assertSame($result->candidates, $result->accepted + $result->denied + $result->skipped
            + $result->authenticationFailures + $result->authorizationFailures + $result->transportFailures + $result->unprocessed);
    }

    /**
     * Distinguish an empty batch from preflight failures without invoking callbacks.
     * @return void
     */
    public function testPreflightAndEmptySelection(): void {
        $this->check(OWebsocket::sendToChannelsDetailed([], '{}'), 0);
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{'), 0, abort: Abort::InvalidJson);
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{}'), 0, abort: Abort::MissingAuthorizer);
        OWebsocket::setChannelAuthorizer(static function (): never { throw new RuntimeException('unexpected'); });
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{}'), 0, abort: Abort::MissingValidator);
        OWebsocket::setValidateMethod(static function (): never { throw new RuntimeException('unexpected'); });
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{}'), 0);
        $stopping = new ReflectionProperty(OWebsocket::class, 'stopping');
        $stopping->setValue(null, true);
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{}'), 0, abort: Abort::Stopping);
        $this->check(OWebsocket::sendToChannelsDetailed([], '{}'), 0, abort: Abort::Stopping);
        self::assertSame([], $this->logs);
    }

    /**
     * Invalid names or list shape fail before callbacks even with a valid member.
     * @return void
     */
    public function testInvalidNamesBeforeSideEffects(): void {
        $socket = $this->member(1, '1');
        $calls = 0;
        OWebsocket::setValidateMethod(static function () use (&$calls): array { $calls++; return ['id' => 1]; });
        OWebsocket::setChannelAuthorizer(static fn (): bool => true);
        foreach ([['room:a', 'invalid name'], ['room:a', 2], ['named' => 'room:a']] as $channels) {
            try {
                OWebsocket::sendToChannelsDetailed($channels, '{}');
                self::fail('Invalid list accepted.');
            } catch (InvalidArgumentException) {
                self::assertSame(0, $calls);
            }
        }
        self::assertSame([], $socket->messages);
    }

    /**
     * Anonymous members are counted, but never passed to credential or policy callbacks.
     * @return void
     */
    public function testUniqueCandidatesAndOrdinaryDenials(): void {
        $first = $this->member(1, '1', ['room:a', 'room:b']);
        $anonymous = $this->member(2, null, ['room:a', 'room:b']);
        $expired = $this->member(3, 'expired');
        $wrong = $this->member(4, 'wrong');
        $denied = $this->member(5, '5');
        $calls = [];
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls): ?array {
            $calls[] = $token;
            return match ($token) {'expired' => null, 'wrong' => ['id' => 999], default => ['id' => (int) $token]};
        });
        OWebsocket::setChannelAuthorizer(static fn (string $channel, int $id): bool => $channel === 'room:b' && $id === 1);
        $this->check(OWebsocket::sendToChannelsDetailed(['room:a', 'room:b', 'room:a'], '{}'), 5, 1, 4);
        self::assertSame(['1', 'expired', 'wrong', '5'], $calls);
        self::assertSame(['{}'], $first->messages);
        foreach ([$anonymous, $expired, $wrong, $denied] as $socket) {
            self::assertSame([], $socket->messages);
        }
        self::assertSame(1, OWebsocket::sendToChannels(['room:a', 'room:b'], '{}'));
        self::assertSame(['{}', '{}'], $first->messages);
    }

    /**
     * An exception and invalid callback result are not ordinary credential denials.
     * @return void
     */
    public function testAuthenticationFailures(): void {
        $first = $this->member(1, '1');
        $second = $this->member(2, '2');
        $third = $this->member(3, '3');
        $policy_calls = 0;
        OWebsocket::setValidateMethod(static fn (string $token): mixed => match ($token) {
            '1' => throw new RuntimeException('private validation details'), '2' => ['id' => false], default => ['id' => 3],
        });
        OWebsocket::setChannelAuthorizer(static function () use (&$policy_calls): bool { $policy_calls++; return true; });
        $result = OWebsocket::sendToChannelDetailed('room:a', '{}');
        $this->check($result, 3, 1, authentication: 2);
        self::assertSame(1, $policy_calls);
        self::assertSame([], $first->messages);
        self::assertSame([], $second->messages);
        self::assertSame(['{}'], $third->messages);
        self::assertStringNotContainsString('private', json_encode([$result, $this->logs], JSON_THROW_ON_ERROR));
    }

    /**
     * Overlap can recover a failed policy attempt; no duplicate recipient accounting.
     * @return void
     */
    public function testOverlappingPolicyFailuresAndRecovery(): void {
        $first = $this->member(1, '1', ['room:a', 'room:b']);
        $second = $this->member(2, '2', ['room:a', 'room:b']);
        $third = $this->member(3, '3', ['room:a', 'room:b']);
        $this->allow();
        OWebsocket::setChannelAuthorizer(static fn (string $channel, int $id): mixed => match (true) {
            $channel === 'room:a' && $id !== 3 => throw new RuntimeException('private-policy'),
            $channel === 'room:b' && $id === 1 => true,
            $channel === 'room:b' && $id === 2 => 1,
            default => false,
        });
        $result = OWebsocket::sendToChannelsDetailed(['room:a', 'room:b', 'room:b'], '{"private":"payload"}');
        $this->check($result, 3, 1, 1, authorization: 1, attempts: 3);
        self::assertSame(['{"private":"payload"}'], $first->messages);
        self::assertSame([], $second->messages);
        self::assertSame([], $third->messages);
        $serialized = json_encode($result, JSON_THROW_ON_ERROR);
        foreach (['private', 'payload', 'room:a', 'room:b'] as $secret) {
            self::assertStringNotContainsString($secret, $serialized);
        }
    }

    /**
     * Transport failure is terminal per recipient, not necessarily a batch abort.
     * @return void
     */
    public function testPartialAndTotalTransportFailure(): void {
        $first = $this->member(1, '1');
        $second = $this->member(2, '2');
        $this->allow();
        $first->onSend = static function (): never { throw new RuntimeException('private transport'); };
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{}'), 2, 1, transport: 1);
        self::assertSame(1, $first->closeCalls);
        self::assertSame(['{}'], $second->messages);
        $second->onSend = $first->onSend;
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{}'), 1, transport: 1);
        self::assertSame(1, $second->closeCalls);
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{}'), 0);
    }

    /**
     * Changed memberships, socket revisions and new members cannot inherit a batch.
     * @return void
     */
    public function testSnapshotChangesAreSkipped(): void {
        $first = $this->member(1, '1');
        $second = $this->member(2, '2');
        $third = $this->member(3, '3');
        $fourth = $this->member(4, '4', []);
        $this->allow();
        OWebsocket::setValidateMethod(static function (string $token): array {
            if ($token === '1') {
                OWebsocket::leaveChannel('room:a', 2);
                OWebsocket::joinChannel('room:a', 2);
                OWebsocket::setCurrentConnectionId(3);
                OWebsocket::setUserData(3, 'replacement');
                OWebsocket::joinChannel('room:a', 3);
                OWebsocket::joinChannel('room:a', 4);
            }
            return ['id' => (int) $token];
        });
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{}'), 3, 1, skipped: 2);
        self::assertSame(['{}'], $first->messages);
        foreach ([$second, $third, $fourth] as $socket) {
            self::assertSame([], $socket->messages);
        }
    }

    /**
     * A deny decision for a removed membership is stale, not a live permission decision.
     * @return void
     */
    public function testRemovedMembershipDuringPolicyIsSkipped(): void {
        $socket = $this->member(1, '1');
        $this->allow();
        OWebsocket::setChannelAuthorizer(static function (): bool {
            OWebsocket::leaveChannel('room:a', 1);
            OWebsocket::joinChannel('room:a', 1);
            return false;
        });
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{}'), 1, skipped: 1);
        self::assertSame([], $socket->messages);
    }

    /**
     * Changing the policy preserves completed sends but aborts the pending batch.
     * @return void
     */
    public function testPolicyReplacementAbortsRemainingRecipients(): void {
        $first = $this->member(1, '1');
        $second = $this->member(2, '2');
        $third = $this->member(3, '3');
        $this->allow();
        OWebsocket::setChannelAuthorizer(static function (string $channel, int $id): bool {
            if ($id === 2) {
                OWebsocket::setChannelAuthorizer(static fn (): bool => true);
            }
            return true;
        });
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{}'), 3, 1, skipped: 1,
            unprocessed: 1, abort: Abort::PolicyChanged);
        self::assertSame(['{}'], $first->messages);
        self::assertSame([], $second->messages);
        self::assertSame([], $third->messages);
    }

    /**
     * Reinstalling the same closure invalidates both token and batch snapshots.
     * @return void
     */
    public function testSameValidatorClosureStillInvalidatesBatch(): void {
        $socket = $this->member(1, '1');
        $this->allow();
        $validator = null;
        $validator = static function () use (&$validator): array {
            OWebsocket::setValidateMethod($validator);
            return ['id' => 1];
        };
        OWebsocket::setValidateMethod($validator);
        self::assertNull(OWebsocket::validateToken('1'));
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{}'), 1, skipped: 1, abort: Abort::ValidatorChanged);
        self::assertSame([], $socket->messages);
    }

    /**
     * An accepted last send can still trigger shutdown; no rollback is implied.
     * @return void
     */
    public function testStoppingAfterLastSendIsReported(): void {
        $socket = $this->member(1, '1');
        $this->allow();
        $socket->onSend = static function (): void {
            (new ReflectionProperty(OWebsocket::class, 'stopping'))->setValue(null, true);
        };
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{}'), 1, 1, abort: Abort::Stopping);
        self::assertSame(['{}'], $socket->messages);
    }

    /**
     * A shutdown requested during validation skips the current socket and aborts the rest.
     * @return void
     */
    public function testStopDuringValidationAbortsUnprocessedRecipients(): void {
        $first = $this->member(1, '1');
        $second = $this->member(2, '2');
        $this->allow();
        $calls = 0;
        OWebsocket::setValidateMethod(static function () use (&$calls): array {
            $calls++;
            (new ReflectionProperty(OWebsocket::class, 'stopping'))->setValue(null, true);
            return ['id' => 1];
        });
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{}'), 2, skipped: 1,
            unprocessed: 1, abort: Abort::Stopping);
        self::assertSame(1, $calls);
        self::assertSame([], $first->messages);
        self::assertSame([], $second->messages);
    }

    /**
     * Technical exceptions survive concurrent batch invalidation.
     * @return void
     */
    public function testCallbackFailureAndAbortAreBothReported(): void {
        $first = $this->member(1, '1');
        $second = $this->member(2, '2');
        $this->allow();
        OWebsocket::setChannelAuthorizer(static function (): never {
            OWebsocket::setChannelAuthorizer(null);
            throw new RuntimeException('private-policy');
        });
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{}'), 2, authorization: 1,
            attempts: 1, unprocessed: 1, abort: Abort::PolicyChanged);
        self::assertSame([], $first->messages);
        self::assertSame([], $second->messages);
    }

    /**
     * Nested protected distribution cannot run from a validator or policy callback.
     * @return void
     */
    public function testRecursiveDistributionIsAborted(): void {
        $socket = $this->member(1, '1');
        $results = [];
        OWebsocket::setValidateMethod(static function () use (&$results): array {
            $results[] = OWebsocket::sendToChannelDetailed('room:a', '{}');
            return ['id' => 1];
        });
        OWebsocket::setChannelAuthorizer(static function () use (&$results): bool {
            $results[] = OWebsocket::sendToChannelDetailed('room:a', '{}');
            return true;
        });
        $this->check(OWebsocket::sendToChannelDetailed('room:a', '{}'), 1, 1);
        self::assertCount(2, $results);
        foreach ($results as $result) {
            $this->check($result, 0, abort: Abort::Reentrant);
        }
        self::assertSame(['{}'], $socket->messages);
        self::assertSame(1, OWebsocket::getCurrentConnectionId());
    }
}
