<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketOperationOutcome as Outcome;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\MemoryConnection;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/** Characterize internal outcomes before exposing aggregate delivery results. */
final class OWebsocketOperationOutcomeTest extends WebsocketTestCase {
    /**
     * Invoke an internal stage without adding a public testing API.
     * @param string $method Internal stage name.
     * @param mixed ...$arguments Stage arguments.
     * @return mixed Internal stage result.
     */
    private function stage(string $method, mixed ...$arguments): mixed {
        return (new ReflectionMethod(OWebsocket::class, $method))->invoke(null, ...$arguments);
    }

    /**
     * Inspect an existing internal snapshot for an exact socket.
     * @param MemoryConnection $socket Registered fixture socket.
     * @return int Current association revision.
     */
    private function revision(MemoryConnection $socket): int {
        return (new ReflectionProperty(OWebsocket::class, 'connections'))->getValue()[$socket->resourceId]['revision'];
    }

    /**
     * Evaluate the installed policy with the supplied association snapshot.
     * @param MemoryConnection $socket Registered fixture socket.
     * @param int $revision Original revision.
     * @return Outcome Policy stage result.
     */
    private function policy(MemoryConnection $socket, int $revision): Outcome {
        return $this->stage('authorizeChannel', (new ReflectionProperty(OWebsocket::class, 'channel_authorizer'))->getValue(),
            'room:12', $socket, $revision);
    }

    /**
     * Distinguish missing validators, ordinary denials and invalid callback results.
     * @return void
     */
    public function testTokenResultDistinguishesDenialAndMisconfiguration(): void {
        self::assertSame(Outcome::Unavailable, $this->stage('validateTokenResult', 'fixture'));
        self::assertNull(OWebsocket::validateToken('fixture'));
        $calls = 0;
        $value = null;
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls, &$value): mixed {
            $calls++;
            return $value;
        });
        self::assertSame(Outcome::Denied, $this->stage('validateTokenResult', ' '));
        self::assertSame(0, $calls);
        self::assertSame(Outcome::Denied, $this->stage('validateTokenResult', 'fixture'));
        foreach ([false, true, 'bad', 1, [], ['id' => null], ['id' => false], ['id' => ' ']] as $value) {
            self::assertSame(Outcome::InvalidCallbackResult, $this->stage('validateTokenResult', 'fixture'));
            self::assertNull(OWebsocket::validateToken('fixture'));
        }
        $value = ['id' => 7, 'role' => 'reader', 'token' => 'private'];
        self::assertSame(['id' => 7, 'role' => 'reader'], $this->stage('validateTokenResult', 'fixture'));
        self::assertSame(['id' => 7, 'role' => 'reader'], OWebsocket::validateToken('fixture'));
    }

    /**
     * Exceptions and recursive token validation cannot be treated as legitimate denials.
     * The recursion guard is released even after an exception.
     * @return void
     */
    public function testTokenCallbackFailureAndReentryAreDistinct(): void {
        $socket = $this->connect(1);
        $observed = [];
        OWebsocket::setValidateMethod(function (string $token) use (&$observed): never {
            $observed = [OWebsocket::getCurrentConnectionId(), $this->stage('validateTokenResult', $token)];
            throw new RuntimeException('fixture-private');
        });
        self::assertSame(Outcome::CallbackFailed, $this->stage('validateTokenResult', 'fixture-token'));
        self::assertSame([null, Outcome::Reentrant], $observed);
        self::assertSame(1, OWebsocket::getCurrentConnectionId());
        self::assertSame('validator_failed', $this->logs[0]['event']);
        self::assertStringNotContainsString('fixture-private', json_encode($this->logs, JSON_THROW_ON_ERROR));
        OWebsocket::setValidateMethod(static fn (): array => ['id' => 7]);
        self::assertSame(['id' => 7], OWebsocket::validateToken('fixture-token'));
        self::assertSame([], $socket->messages);
    }

    /**
     * A validator replacement invalidates the pending claims.
     * @return void
     */
    public function testValidatorReplacementIsStale(): void {
        OWebsocket::setValidateMethod(static function (): array {
            OWebsocket::setValidateMethod(static fn (): ?array => null);
            return ['id' => 7];
        });
        self::assertSame(Outcome::Stale, $this->stage('validateTokenResult', 'fixture'));
        self::assertNull(OWebsocket::validateToken('fixture'));
    }

    /**
     * Connection validation refreshes claims only for the same authorized identity.
     * @return void
     */
    public function testConnectionStagePreservesIdentityAndClaims(): void {
        $socket = $this->connect(1);
        self::assertSame(Outcome::Denied, $this->stage('validateConnection', $socket, $this->revision($socket)));
        OWebsocket::setUserData(7, 'fixture', ['old' => true]);
        $revision = $this->revision($socket);
        self::assertSame(Outcome::Unavailable, $this->stage('validateConnection', $socket, $revision));
        OWebsocket::setValidateMethod(static fn (): array => ['id' => 8]);
        self::assertSame(Outcome::Denied, $this->stage('validateConnection', $socket, $revision));
        self::assertSame(['id' => 7, 'token' => 'fixture', 'old' => true], OWebsocket::getUserData());
        OWebsocket::setValidateMethod(static fn (): array => ['id' => '7', 'fresh' => true, 'token' => 'ignored']);
        self::assertSame(Outcome::Success, $this->stage('validateConnection', $socket, $revision));
        self::assertSame(['id' => 7, 'token' => 'fixture', 'fresh' => true], OWebsocket::getUserData());
        OWebsocket::setUserData(7, 'other');
        self::assertSame(Outcome::Stale, $this->stage('validateConnection', $socket, $revision));
    }

    /**
     * A removed connection is stale even when the validator returns an ordinary denial.
     * @return void
     */
    public function testRevocationDuringValidationIsNotOrdinaryDenial(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture');
        $revision = $this->revision($socket);
        OWebsocket::setValidateMethod(static function (): ?array {
            OWebsocket::revokeConnection(1);
            return null;
        });
        self::assertSame(Outcome::Stale, $this->stage('validateConnection', $socket, $revision));
        self::assertSame(1, $socket->closeCalls);
        self::assertNull(OWebsocket::getCurrentConnectionId());
    }

    /**
     * Only strict booleans are legitimate decisions; exceptions remain sanitized.
     * @return void
     */
    public function testPolicyDecisionsAndFailures(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture');
        $revision = $this->revision($socket);
        foreach ([true, false, 1, null, 'true', []] as $result) {
            OWebsocket::setChannelAuthorizer(static fn (): mixed => $result);
            self::assertSame(match ($result) {
                true => Outcome::Success, false => Outcome::Denied, default => Outcome::InvalidCallbackResult,
            }, $this->policy($socket, $revision));
        }
        $observed = [];
        OWebsocket::setChannelAuthorizer(function () use ($socket, $revision, &$observed): never {
            $observed = [OWebsocket::getCurrentConnectionId(), $this->policy($socket, $revision)];
            throw new RuntimeException('private-policy');
        });
        self::assertSame(Outcome::CallbackFailed, $this->policy($socket, $revision));
        self::assertSame([null, Outcome::Reentrant], $observed);
        self::assertSame('channel_authorizer_failed', $this->logs[0]['event']);
        self::assertStringNotContainsString('private-policy', json_encode($this->logs, JSON_THROW_ON_ERROR));
        OWebsocket::setChannelAuthorizer(static fn (): bool => true);
        self::assertSame(Outcome::Success, $this->policy($socket, $revision));
        self::assertSame(1, OWebsocket::getCurrentConnectionId());
    }

    /**
     * A replacement policy or changed association invalidates an authorization snapshot.
     * @return void
     */
    public function testPolicyChangesAreStale(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture');
        $revision = $this->revision($socket);
        OWebsocket::setChannelAuthorizer(static function (): bool {
            OWebsocket::setChannelAuthorizer(static fn (): bool => true);
            return true;
        });
        self::assertSame(Outcome::Stale, $this->policy($socket, $revision));
        OWebsocket::setChannelAuthorizer(static function (): bool {
            OWebsocket::setCurrentConnectionId(1);
            OWebsocket::setUserData(7, 'replacement');
            return false;
        });
        self::assertSame(Outcome::Stale, $this->policy($socket, $revision));
    }

    /**
     * Stop is distinct from a denial and must prevent callbacks and transport writes.
     * @return void
     */
    public function testStoppingPreventsStages(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture');
        $revision = $this->revision($socket);
        $calls = 0;
        OWebsocket::setValidateMethod(static function () use (&$calls): array { $calls++; return ['id' => 7]; });
        OWebsocket::setChannelAuthorizer(static function () use (&$calls): bool { $calls++; return true; });
        (new ReflectionProperty(OWebsocket::class, 'stopping'))->setValue(null, true);
        self::assertSame(Outcome::Stopping, $this->stage('validateConnection', $socket, $revision));
        self::assertSame(Outcome::Stopping, $this->policy($socket, $revision));
        self::assertSame(Outcome::Stopping, $this->stage('deliver', $socket, '{}'));
        self::assertSame(0, $calls);
        self::assertSame([], $socket->messages);
    }

    /**
     * Distinguish skipped transport, completed invocation and thrown send.
     * @return void
     */
    public function testTransportResultsRetainCleanupAndContext(): void {
        $first = $this->connect(1);
        $second = $this->connect(2);
        self::assertSame(Outcome::Success, $this->stage('deliver', $first, '{}'));
        self::assertSame(['{}'], $first->messages);
        $first->onSend = static function (): never { throw new RuntimeException('private-transport'); };
        self::assertSame(Outcome::TransportFailed, $this->stage('deliver', $first, '{}'));
        self::assertSame(1, $first->closeCalls);
        self::assertSame(Outcome::Stale, $this->stage('deliver', $first, '{}'));
        self::assertSame(2, OWebsocket::getCurrentConnectionId());
        self::assertSame([], $second->messages);
        self::assertSame('transport_send_failed', $this->logs[0]['event']);
        self::assertStringNotContainsString('private-transport', json_encode($this->logs, JSON_THROW_ON_ERROR));
    }

    /**
     * Even a positive callback cannot authorize a connection after shutdown starts.
     * @return void
     */
    public function testStopDuringCallbackInvalidatesPositiveDecision(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture', ['old' => true]);
        $revision = $this->revision($socket);
        $stopping = new ReflectionProperty(OWebsocket::class, 'stopping');
        OWebsocket::setValidateMethod(static function () use ($stopping): array {
            $stopping->setValue(null, true);
            return ['id' => 7, 'fresh' => true];
        });
        self::assertSame(Outcome::Stopping, $this->stage('validateConnection', $socket, $revision));
        self::assertSame(['id' => 7, 'token' => 'fixture', 'old' => true], OWebsocket::getUserData());
        $stopping->setValue(null, false);
        OWebsocket::setChannelAuthorizer(static function () use ($stopping): bool {
            $stopping->setValue(null, true);
            return true;
        });
        self::assertSame(Outcome::Stopping, $this->policy($socket, $revision));
        self::assertSame([], $socket->messages);
    }

    /**
     * A completed send is counted even if the socket closes during that call.
     * This is deliberately not a receipt or a guarantee of peer delivery.
     * @return void
     */
    public function testTransportCompletionDoesNotImplyLiveRecipient(): void {
        $socket = $this->connect(1);
        $socket->onSend = static function (): void {
            OWebsocket::revokeConnection(1);
        };
        self::assertSame(Outcome::Success, $this->stage('deliver', $socket, '{}'));
        self::assertFalse(OWebsocket::isRegisteredConnection($socket));
        self::assertSame(Outcome::Stale, $this->stage('deliver', $socket, '{}'));
        self::assertSame(1, $socket->closeCalls);
    }
}
