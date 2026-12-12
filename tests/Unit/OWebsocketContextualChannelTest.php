<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use InvalidArgumentException;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketChannelContext as Context;
use Osumi\OsumiFramework\Plugins\OWebsocketChannelOperation as Operation;
use Osumi\OsumiFramework\Plugins\OWebsocketDeliveryAbortReason as Abort;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\MemoryConnection;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use ReflectionProperty;
use RuntimeException;
use WeakReference;

/** Context is explicit, bounded and never a substitute for fresh authorization. */
final class OWebsocketContextualChannelTest extends WebsocketTestCase {
    /**
     * Register a synthetic authenticated member of the requested channels.
     * @param int $id Socket and user ID.
     * @param list<string> $channels Trusted fixture memberships.
     * @return MemoryConnection Fixture socket.
     */
    private function member(int $id, array $channels = ['room:a']): MemoryConnection {
        $socket = $this->connect($id);
        OWebsocket::setUserData($id, (string) $id, ['old' => true]);
        foreach ($channels as $channel) {
            self::assertTrue(OWebsocket::joinChannel($channel));
        }
        return $socket;
    }

    /**
     * Install a synthetic validator with fresh connection-local claims.
     * @return void
     */
    private function validator(): void {
        OWebsocket::setValidateMethod(static fn (string $token): array => ['id' => (int) $token, 'role' => 'reader', 'token' => 'private-token']);
    }

    /**
     * Context preserves scalar types, presence, and a detached copy of references.
     * @return void
     */
    public function testContextIsImmutableAndPreservesScalars(): void {
        $name = 'original';
        $values = ['name' => &$name, 'count' => 2, 'active' => false, 'ratio' => 1.5, 'empty' => null];
        $context = new Context($values);
        $name = 'changed';
        $copy = $context->getValues();
        $copy['name'] = 'another';
        self::assertSame('original', $context->get('name'));
        self::assertSame(2, $context->get('count'));
        self::assertSame(false, $context->get('active'));
        self::assertSame(1.5, $context->get('ratio'));
        self::assertNull($context->get('empty'));
        self::assertTrue($context->has('empty'));
        self::assertFalse($context->has('missing'));
        self::assertNull($context->get('missing'));
        self::assertSame('{}', json_encode($context, JSON_THROW_ON_ERROR));
        self::assertSame([], (new Context())->getValues());
    }

    /**
     * Reject recursive/mutable values and enforce all budgets without exposing content.
     * @return void
     */
    public function testContextBudgetsAndInvalidValues(): void {
        $wide = [];
        for ($i = 0; $i < 33; $i++) {
            $wide['key' . $i] = null;
        }
        foreach ([['' => 'private'], ['0' => 'private'], ['bad name' => true], [str_repeat('k', 65) => null],
            ['x' => []], ['x' => new \stdClass()], ['x' => INF], ['x' => NAN], ['x' => str_repeat('x', 1025)],
            $wide, array_fill_keys(['a', 'b', 'c', 'd'], str_repeat('x', 1024))] as $values) {
            try {
                new Context($values);
                self::fail('Invalid context accepted.');
            } catch (InvalidArgumentException $e) {
                self::assertStringNotContainsString('private', $e->getMessage());
            }
        }
        self::assertSame(32, count((new Context(array_slice($wide, 0, 32, true)))->getValues()));
        $boundary = new Context(['a' => str_repeat('x', 1024), 'b' => str_repeat('x', 1024),
            'c' => str_repeat('x', 1024), 'd' => str_repeat('x', 1020)]);
        self::assertSame(1020, strlen($boundary->get('d')));
        self::assertTrue((new Context([str_repeat('k', 64) => 'x']))->has(str_repeat('k', 64)));
    }

    /**
     * Legacy methods cannot bypass a contextual policy; context cannot be silently ignored.
     * @return void
     */
    public function testPreflightRequiresMatchingPolicyAndContext(): void {
        $socket = $this->member(1);
        $calls = 0;
        OWebsocket::setValidateMethod(static function () use (&$calls): array { $calls++; return ['id' => 1]; });
        $policy = static function () use (&$calls): bool { $calls++; return true; };
        OWebsocket::setContextualChannelAuthorizer($policy);
        self::assertSame(0, OWebsocket::sendToChannel('room:a', '{}'));
        self::assertSame(0, OWebsocket::sendToChannels(['room:a'], '{}'));
        $result = OWebsocket::sendToChannelDetailed('room:a', '{}');
        self::assertSame(Abort::ContextRequired, $result->abortReason);
        self::assertSame(0, $result->candidates);
        self::assertFalse(OWebsocket::sendToChannelsDetailed([], '{}')->aborted);
        OWebsocket::setChannelAuthorizer($policy);
        self::assertSame(Abort::ContextUnsupported, OWebsocket::sendToChannelDetailed('room:a', '{}', new Context())->abortReason);
        self::assertSame(0, $calls);
        self::assertSame([], $socket->messages);
        self::assertSame(1, OWebsocket::sendToChannel('room:a', '{}'));
        self::assertSame(2, $calls);
    }

    /**
     * Join and send are separate operations and receive fresh claims without implicit socket context.
     * @return void
     */
    public function testJoinAndSendHaveExplicitDistinctArguments(): void {
        $socket = $this->member(7, []);
        $this->validator();
        $seen = [];
        $context = new Context(['subject' => 'document:42']);
        OWebsocket::setContextualChannelAuthorizer(static function (string $channel, int|string $id, array $claims,
            Operation $operation, ?Context $metadata) use (&$seen): bool {
            $seen[] = [$channel, $id, $claims, $operation, $metadata, OWebsocket::getCurrentConnectionId()];
            return true;
        });
        self::assertTrue(OWebsocket::joinAuthorizedChannel('room:a'));
        self::assertSame(1, OWebsocket::sendToChannelDetailed('room:a', '{}', $context)->accepted);
        self::assertSame([['room:a', 7, ['role' => 'reader'], Operation::Join, null, null],
            ['room:a', 7, ['role' => 'reader'], Operation::Send, $context, null]], $seen);
        self::assertSame(7, OWebsocket::getCurrentConnectionId());
        self::assertSame(['{}'], $socket->messages);
    }

    /**
     * Same channel, different event metadata; union still sends at most once per socket.
     * @return void
     */
    public function testContextChangesAudienceWithoutChangingMembership(): void {
        $one = $this->member(1, ['room:a', 'room:b']);
        $two = $this->member(2, ['room:a', 'room:b']);
        $this->validator();
        OWebsocket::setContextualChannelAuthorizer(static fn (string $channel, int|string $id, array $claims,
            Operation $operation, ?Context $context): bool => $operation === Operation::Send
                && $channel === 'room:b' && $context?->get('recipient') === $id);
        foreach ([1, 2] as $id) {
            $result = OWebsocket::sendToChannelsDetailed(['room:a', 'room:b', 'room:a'], '{"message":' . $id . '}', new Context(['recipient' => $id]));
            self::assertSame([2, 1, 1, false], [$result->candidates, $result->accepted, $result->denied, $result->aborted]);
        }
        self::assertSame(['{"message":1}'], $one->messages);
        self::assertSame(['{"message":2}'], $two->messages);
        self::assertSame(['room:a', 'room:b'], OWebsocket::getConnectionChannels(1));
    }

    /**
     * Contextual authorization uses connection-local claims, not shared user metadata.
     * @return void
     */
    public function testSameUserSessionsAreAuthorizedIndependently(): void {
        $one = $this->connect(1);
        OWebsocket::setUserData(7, 'session-a');
        self::assertTrue(OWebsocket::joinChannel('room:a'));
        $two = $this->connect(2);
        OWebsocket::setUserData(7, 'session-b');
        self::assertTrue(OWebsocket::joinChannel('room:a'));
        OWebsocket::setValidateMethod(static fn (string $token): array => ['id' => 7, 'permission' => $token === 'session-a']);
        OWebsocket::setContextualChannelAuthorizer(static fn (string $channel, int|string $id, array $claims,
            Operation $operation, ?Context $context): bool => $operation === Operation::Send && $id === 7
            && ($claims['permission'] ?? false) === true && $context?->get('kind') === 'changed');
        $result = OWebsocket::sendToChannelDetailed('room:a', '{}', new Context(['kind' => 'changed']));
        self::assertSame([2, 1, 1], [$result->candidates, $result->accepted, $result->denied]);
        self::assertSame(['{}'], $one->messages);
        self::assertSame([], $two->messages);
    }

    /**
     * Replacing the contextual policy during credential validation never invokes the replacement.
     * @return void
     */
    public function testPolicySwitchDuringCredentialValidationAborts(): void {
        $one = $this->member(1);
        $two = $this->member(2);
        $policyCalls = 0;
        $policy = static function () use (&$policyCalls): bool { $policyCalls++; return true; };
        OWebsocket::setContextualChannelAuthorizer($policy);
        OWebsocket::setValidateMethod(static function () use ($policy): array {
            OWebsocket::setChannelAuthorizer($policy);
            return ['id' => 1];
        });
        $result = OWebsocket::sendToChannelDetailed('room:a', '{}', new Context());
        self::assertSame([2, 0, 1, 1, Abort::PolicyChanged], [$result->candidates, $result->accepted,
            $result->skipped, $result->unprocessed, $result->abortReason]);
        self::assertSame(0, $policyCalls);
        self::assertSame([], $one->messages);
        self::assertSame([], $two->messages);
    }

    /**
     * Errors remain technical, recovered failures are counted and metadata never enters the report or logs.
     * @return void
     */
    public function testContextualFailuresAndSanitizedResult(): void {
        $socket = $this->member(1, ['room:a', 'room:b']);
        $this->validator();
        OWebsocket::setContextualChannelAuthorizer(static function (string $channel, int|string $id, array $claims,
            Operation $operation, ?Context $context): bool {
            if ($channel === 'room:a') {
                throw new RuntimeException('private-context-' . $context?->get('reference'));
            }
            return true;
        });
        $context = new Context(['reference' => 'private-value']);
        $result = OWebsocket::sendToChannelsDetailed(['room:a', 'room:b'], '{}', $context);
        self::assertSame([1, 1, 0, 1], [$result->candidates, $result->accepted, $result->authorizationFailures, $result->authorizationAttemptFailures]);
        $failed = OWebsocket::sendToChannelDetailed('room:a', '{}', $context);
        self::assertSame([0, 1, 1], [$failed->accepted, $failed->authorizationFailures, $failed->authorizationAttemptFailures]);
        self::assertSame(['{}'], $socket->messages);
        self::assertStringNotContainsString('private-value', json_encode([$result, $failed, $this->logs, OWebsocket::getDiagnostics()], JSON_THROW_ON_ERROR));
        self::assertSame(['channel_authorizer_failed', 'channel_authorizer_failed'], array_column($this->logs, 'event'));
        OWebsocket::setContextualChannelAuthorizer(static fn (): int => 1);
        self::assertSame(1, OWebsocket::sendToChannelDetailed('room:b', '{}', $context)->authorizationFailures);
    }

    /**
     * Nested attempts from a validator or policy are rejected regardless of context.
     * @return void
     */
    public function testContextualReentryIsRejected(): void {
        $socket = $this->member(1);
        $inner = [];
        OWebsocket::setValidateMethod(static function () use (&$inner): array {
            $inner[] = OWebsocket::sendToChannelDetailed('room:a', '{}', new Context(['kind' => 'inner']))->abortReason;
            return ['id' => 1];
        });
        OWebsocket::setContextualChannelAuthorizer(static function (string $channel, int|string $id, array $claims,
            Operation $operation, ?Context $context) use (&$inner): bool {
            $inner[] = OWebsocket::sendToChannelDetailed('room:a', '{}', new Context(['kind' => 'inner']))->abortReason;
            $inner[] = OWebsocket::joinAuthorizedChannel('room:b', 1);
            return $context?->get('kind') === 'outer';
        });
        self::assertSame(1, OWebsocket::sendToChannelDetailed('room:a', '{}', new Context(['kind' => 'outer']))->accepted);
        self::assertSame([Abort::Reentrant, Abort::Reentrant, false], $inner);
        self::assertSame(['{}'], $socket->messages);
    }

    /**
     * Reinstalling a policy or changing membership during contextual authorization invalidates the snapshot.
     * @return void
     */
    public function testPolicyReplacementAndStaleMembership(): void {
        $socket = $this->member(1);
        $this->validator();
        $policy = null;
        $policy = static function () use (&$policy): bool {
            OWebsocket::setContextualChannelAuthorizer($policy);
            return true;
        };
        OWebsocket::setContextualChannelAuthorizer($policy);
        $context = new Context();
        $result = OWebsocket::sendToChannelDetailed('room:a', '{}', $context);
        self::assertSame([0, 1, Abort::PolicyChanged], [$result->accepted, $result->skipped, $result->abortReason]);
        OWebsocket::setContextualChannelAuthorizer(static function (): bool {
            OWebsocket::leaveChannel('room:a', 1);
            OWebsocket::joinChannel('room:a', 1);
            return true;
        });
        $result = OWebsocket::sendToChannelDetailed('room:a', '{}', $context);
        self::assertSame([0, 1, false], [$result->accepted, $result->skipped, $result->aborted]);
        self::assertSame([], $socket->messages);
    }

    /**
     * A transport callback cannot recursively distribute while a contextual batch is active.
     * @return void
     */
    public function testContextualTransportReentryAndCleanup(): void {
        $socket = $this->member(1);
        $this->validator();
        OWebsocket::setContextualChannelAuthorizer(static fn (): bool => true);
        $inner = [];
        $socket->onSend = static function () use (&$inner): void {
            $inner[] = OWebsocket::sendToChannelDetailed('room:a', '{}', new Context())->abortReason;
            OWebsocket::setChannelAuthorizer(static fn (): bool => true);
            $inner[] = OWebsocket::sendToChannel('room:a', '{}');
        };
        $context = new Context();
        $ref = WeakReference::create($context);
        $result = OWebsocket::sendToChannelDetailed('room:a', '{}', $context);
        self::assertSame([1, Abort::PolicyChanged], [$result->accepted, $result->abortReason]);
        self::assertSame([Abort::Reentrant, 0], $inner);
        unset($context);
        self::assertNull($ref->get());
        $socket->onSend = null;
        self::assertSame(1, OWebsocket::sendToChannel('room:a', '{}'));
        self::assertSame(['{}', '{}'], $socket->messages);
    }

    /**
     * Context is released after exceptions and aborts, and policy switching restores the old API.
     * @return void
     */
    public function testContextLifetimeAndPolicySwitch(): void {
        $socket = $this->member(1);
        $this->validator();
        OWebsocket::setContextualChannelAuthorizer(static function (): never { throw new RuntimeException('private'); });
        $context = new Context(['subject' => 'document:42']);
        $ref = WeakReference::create($context);
        self::assertSame(1, OWebsocket::sendToChannelDetailed('room:a', '{}', $context)->authorizationFailures);
        unset($context);
        self::assertNull($ref->get());
        OWebsocket::setContextualChannelAuthorizer(static function (): bool {
            (new ReflectionProperty(OWebsocket::class, 'stopping'))->setValue(null, true);
            return true;
        });
        $context = new Context();
        $ref = WeakReference::create($context);
        self::assertSame(Abort::Stopping, OWebsocket::sendToChannelDetailed('room:a', '{}', $context)->abortReason);
        unset($context);
        self::assertNull($ref->get());
        (new ReflectionProperty(OWebsocket::class, 'stopping'))->setValue(null, false);
        OWebsocket::setContextualChannelAuthorizer(null);
        self::assertSame(Abort::MissingAuthorizer, OWebsocket::sendToChannelDetailed('room:a', '{}')->abortReason);
        $arity = 0;
        OWebsocket::setChannelAuthorizer(static function () use (&$arity): bool { $arity = func_num_args(); return true; });
        self::assertSame(1, OWebsocket::sendToChannel('room:a', '{}'));
        self::assertSame(3, $arity);
        self::assertSame(['{}'], $socket->messages);
    }
}
