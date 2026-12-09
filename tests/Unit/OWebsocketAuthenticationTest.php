<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Error;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\OWebsocketHandler;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleEvent as Event;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleNotification as Notification;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\EchoComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\MemoryConnection;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network\LifecycleProbeComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use RuntimeException;

/** Regression coverage of live credential validation and explicit login. */
final class OWebsocketAuthenticationTest extends WebsocketTestCase {
    /**
     * Register a protected action whose invocations are observable.
     * @return void
     */
    private function registerGuarded(): void {
        LifecycleProbeComponent::$calls = 0;
        LifecycleProbeComponent::$events = [];
        OWebsocketAction::register('guarded', LifecycleProbeComponent::class, true);
    }

    /**
     * One validator call per guarded message, including consecutive messages.
     * Replaces the legacy double-validation test.
     * @return void
     */
    public function testProtectedActionValidatesExactlyOnce(): void {
        $socket = $this->connect(1);
        $calls = 0;
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls): array {
            $calls++;
            return ['id' => 7];
        });
        OWebsocket::setUserData(7, 'fixture-token');
        $this->registerGuarded();
        OWebsocket::handleMessage('{"action":"guarded","data":{}}');
        self::assertSame(1, $calls);
        OWebsocket::handleMessage('{"action":"guarded","data":{}}');
        self::assertSame(2, $calls);
        self::assertSame(2, LifecycleProbeComponent::$calls);
        self::assertCount(2, $socket->messages);
    }

    /**
     * Empty credentials and malformed identities fail without type coercion.
     * @return void
     */
    public function testValidatorRejectsEmptyTokensAndMalformedIdentities(): void {
        $calls = 0;
        $result = ['id' => 7];
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls, &$result): mixed {
            $calls++;
            return $result;
        });
        foreach (['', " \t\n"] as $token) {
            self::assertNull(OWebsocket::validateToken($token));
        }
        self::assertSame(0, $calls);
        foreach ([null, false, 1, new \stdClass(), [], ['id' => null], ['id' => []],
            ['id' => true], ['id' => 7.0], ['id' => ''], ['id' => '  '], ['id' => new \stdClass()]] as $invalid) {
            $result = $invalid;
            self::assertNull(OWebsocket::validateToken('fixture-token'));
        }
        foreach ([0, 7, '7', 'user-7', '07'] as $id) {
            $result = ['id' => $id, 'token' => 'not-authoritative', 'scope' => 'read'];
            self::assertSame(['id' => $id, 'scope' => 'read'], OWebsocket::validateToken('fixture-token'));
        }
    }

    /**
     * Validator failures deny the action, log a generic error, and allow recovery.
     * @return void
     */
    public function testValidatorThrowablesAreIsolated(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        $this->registerGuarded();
        OWebsocket::setLogger(null); // Exercise the real default sink in an isolated file.
        $log = tempnam(sys_get_temp_dir(), 'ws-auth-');
        self::assertIsString($log);
        $previousLog = ini_get('error_log');
        ini_set('error_log', $log);
        try {
            foreach ([new RuntimeException('fixture-private-exception'), new Error('fixture-private-error')] as $error) {
                OWebsocket::setValidateMethod(static function (string $token) use ($error): never { throw $error; });
                OWebsocket::handleMessage('{"action":"guarded","data":{}}');
            }
            self::assertSame(0, LifecycleProbeComponent::$calls);
            foreach ($socket->messages as $response) {
                self::assertSame(['status' => 'error', 'error' => 'unauthorized'], json_decode($response, true, 512, JSON_THROW_ON_ERROR));
            }
            self::assertCount(2, $socket->messages);
            $contents = (string) file_get_contents($log);
            self::assertStringContainsString('Token validator failed.', $contents);
            self::assertStringNotContainsString('fixture-private', $contents);
            self::assertStringNotContainsString('fixture-token', $contents);
            OWebsocket::setValidateMethod(static fn (string $token): array => ['id' => 7]);
            OWebsocket::handleMessage('{"action":"guarded","data":{}}');
            self::assertSame(1, LifecycleProbeComponent::$calls);
            self::assertSame(1, OWebsocket::getCurrentConnectionId());
        } finally {
            ini_set('error_log', (string) $previousLog);
            unlink($log);
        }
    }

    /**
     * A validator must not silently switch a protected action to another user.
     * @return void
     */
    public function testIdentityMismatchDoesNotReassociate(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        OWebsocket::setValidateMethod(static fn (string $token): array => ['id' => 8]);
        $this->registerGuarded();
        self::assertFalse(OWebsocket::isAuthenticated());
        OWebsocket::handleMessage('{"action":"guarded","data":{}}');
        self::assertSame(0, LifecycleProbeComponent::$calls);
        self::assertSame(7, OWebsocket::getUserData()['id']);
        self::assertNull(OWebsocket::getUserData(8));
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'], json_decode($socket->messages[0], true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Canonical numeric-string aliases are accepted; leading-zero strings differ.
     * @return void
     */
    public function testIdentityComparisonFollowsUserIndex(): void {
        $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        OWebsocket::setValidateMethod(static fn (string $token): array => ['id' => '7']);
        self::assertTrue(OWebsocket::isAuthenticated());
        OWebsocket::setValidateMethod(static fn (string $token): array => ['id' => '07']);
        self::assertFalse(OWebsocket::isAuthenticated());
    }

    /**
     * A protected action receives fresh authoritative claims, not stale grants.
     * @return void
     */
    public function testProtectedActionReplacesStaleSessionClaims(): void {
        $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token', ['admin' => true, 'scope' => 'old']);
        OWebsocket::setValidateMethod(static fn (string $token): array => ['id' => 7, 'scope' => 'read', 'token' => 'ignored']);
        OWebsocketAction::register('guarded', EchoComponent::class, true);
        OWebsocket::handleMessage('{"action":"guarded","data":{}}');
        self::assertSame(['id' => 7, 'token' => 'fixture-token', 'scope' => 'read'], OWebsocket::getUserData());
    }

    /**
     * Association does not guarantee validity; each check sees the latest result.
     * @return void
     */
    public function testAuthenticationIsNotCached(): void {
        $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        self::assertTrue(OWebsocket::hasUserData());
        self::assertFalse(OWebsocket::isAuthenticated());
        $valid = true;
        OWebsocket::setValidateMethod(static function (string $token) use (&$valid): ?array {
            return $valid ? ['id' => 7] : null;
        });
        self::assertTrue(OWebsocket::isAuthenticated());
        OWebsocket::setUserData(7, 'fixture-token', ['old_grant' => true]);
        self::assertTrue(OWebsocket::isAuthenticated());
        self::assertSame(['id' => 7, 'token' => 'fixture-token'], OWebsocket::getUserData());
        $valid = false;
        self::assertFalse(OWebsocket::isAuthenticated());
        self::assertTrue(OWebsocket::hasUserData());
    }

    /**
     * Validator callbacks run without implicit context and restore the caller.
     * @return void
     */
    public function testValidatorRunsWithoutConnectionContext(): void {
        $first = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        $second = $this->connect(2);
        OWebsocket::setCurrentConnectionId(1);
        $context = 'not-called';
        OWebsocket::setValidateMethod(static function (string $token) use (&$context): array {
            $context = OWebsocket::getCurrentConnectionId();
            OWebsocket::send('{}');
            OWebsocket::setCurrentConnectionId(2);
            return ['id' => 7];
        });
        self::assertTrue(OWebsocket::isAuthenticated());
        self::assertNull($context);
        self::assertSame(1, OWebsocket::getCurrentConnectionId());
        self::assertSame([], $first->messages);
        self::assertSame([], $second->messages);
    }

    /**
     * An intervening credential change, even an ABA change, rejects the snapshot.
     * @return void
     */
    public function testValidatorCannotAuthorizeReplacedCredentials(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        $this->registerGuarded();
        OWebsocket::setValidateMethod(static function (string $token): array {
            OWebsocket::setCurrentConnectionId(1);
            OWebsocket::setUserData(8, 'other-token');
            OWebsocket::setUserData(7, $token);
            return ['id' => 7];
        });
        OWebsocket::handleMessage('{"action":"guarded","data":{}}');
        self::assertSame(0, LifecycleProbeComponent::$calls);
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'], json_decode($socket->messages[0], true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * A replacement socket with the same resource ID cannot inherit authorization.
     * @return void
     */
    public function testValidatorCannotAuthorizeReplacementSocket(): void {
        $old = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        $new = new MemoryConnection(1);
        $this->registerGuarded();
        OWebsocket::setValidateMethod(static function (string $token) use ($old, $new): array {
            (new OWebsocketHandler())->onClose($old);
            OWebsocket::addConnection($new);
            OWebsocket::setCurrentConnectionId(1);
            OWebsocket::setUserData(7, $token);
            return ['id' => 7];
        });
        OWebsocket::handleMessage('{"action":"guarded","data":{}}');
        self::assertSame(0, LifecycleProbeComponent::$calls);
        self::assertSame([], $old->messages);
        self::assertSame([], $new->messages);
        self::assertNull(OWebsocket::getCurrentConnectionId());
    }

    /**
     * Nested validator calls are rejected and replacing the validator invalidates its result.
     * @return void
     */
    public function testRecursiveAndReplacedValidatorResultsAreRejected(): void {
        $nested = 'not-called';
        OWebsocket::setValidateMethod(static function (string $token) use (&$nested): array {
            $nested = OWebsocket::validateToken($token);
            OWebsocket::setValidateMethod(static fn (string $token): ?array => null);
            return ['id' => 7];
        });
        self::assertNull(OWebsocket::validateToken('fixture-token'));
        self::assertNull($nested);
        self::assertNull(OWebsocket::validateToken('fixture-token'));
    }

    /**
     * Explicit login validates once and emits a credential-free authentication event.
     * Revalidation and trusted association alone do not emit login events.
     * @return void
     */
    public function testExplicitAuthenticationEmitsSuccessfulLogin(): void {
        $this->connect(1);
        $calls = 0;
        $events = [];
        OWebsocket::on(Event::UserAuthenticated, static function (Notification $event) use (&$events): void {
            $events[] = [$event->connection_id, $event->user_id, $event->user_connection_count, $event->reason, OWebsocket::getCurrentConnectionId()];
        });
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls): ?array {
            $calls++;
            return $token === 'valid' ? ['id' => 7, 'scope' => 'read'] : null;
        });
        OWebsocket::setUserData(7, 'unvalidated');
        self::assertSame([], $events);
        self::assertTrue(OWebsocket::authenticate('valid'));
        self::assertSame(1, $calls);
        self::assertSame([[1, 7, 1, 'authentication', null]], $events);
        self::assertSame(['id' => 7, 'token' => 'valid', 'scope' => 'read'], OWebsocket::getUserData());
        self::assertTrue(OWebsocket::isAuthenticated());
        self::assertSame(2, $calls);
        self::assertCount(1, $events);
        self::assertFalse(OWebsocket::authenticate('invalid'));
        self::assertSame(3, $calls);
        self::assertSame('valid', OWebsocket::getUserData()['token']);
        self::assertCount(1, $events);
    }

    /**
     * An authentication listener may revoke the just-established socket.
     * @return void
     */
    public function testAuthenticationListenerCanInvalidateLogin(): void {
        $socket = $this->connect(1);
        OWebsocket::setValidateMethod(static fn (string $token): array => ['id' => 7]);
        OWebsocket::on(Event::UserAuthenticated, static function (Notification $event): void {
            OWebsocket::clearUserData($event->user_id);
        });
        self::assertFalse(OWebsocket::authenticate('fixture-token'));
        self::assertSame(1, $socket->closeCalls);
        self::assertNull(OWebsocket::getCurrentConnectionId());
        self::assertNull(OWebsocket::getUserData(7));
    }
}
