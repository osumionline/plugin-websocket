<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\OWebsocketError;
use Osumi\OsumiFramework\Plugins\OWebsocketMessageEnvelope;
use InvalidArgumentException;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\EchoComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\InvalidResponseComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\ThrowingComponent;

/** Regression coverage of JSON, dispatch and authentication contracts. */
final class OWebsocketMessageTest extends WebsocketTestCase {
    /**
     * Recognize syntactically valid JSON without requiring a message envelope.
     *
     * @return void
     */
    public function testJsonSyntax(): void {
        self::assertTrue(OWebsocket::isValidJson('{}'));
        self::assertTrue(OWebsocket::isValidJson('null'));
        self::assertTrue(OWebsocket::isValidJson('[]'));
        self::assertFalse(OWebsocket::isValidJson('{'));
    }

    /**
     * Report malformed JSON.
     *
     * @return void
     */
    public function testInvalidJson(): void {
        $connection = $this->connect(1);
        OWebsocket::handleMessage('{');
        self::assertSame([['status' => 'error', 'error' => 'invalid_json']], array_map(fn (string $m): array => json_decode($m, true, 512, JSON_THROW_ON_ERROR), $connection->messages));
    }

    /**
     * Reject missing, invalid or empty action and non-object data.
     *
     * @return void
     */
    public function testInvalidEnvelope(): void {
        $connection = $this->connect(1);
        foreach (['null', '{}', '{"action":1,"data":{}}', '{"action":" ","data":{}}', '{"action":"ping"}', '{"action":"ping","data":[1]}', '{"action":"ping","data":null}'] as $message) {
            OWebsocket::handleMessage($message);
        }
        self::assertCount(7, $connection->messages);
        foreach ($connection->messages as $response) {
            self::assertSame(['status' => 'error', 'error' => 'bad_request'], json_decode($response, true, 512, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * Replace the last legacy characterization: an empty array is not an object.
     * @return void
     */
    public function testEmptyArrayRejectedAndEmptyObjectAccepted(): void {
        $connection = $this->connect(1);
        OWebsocketAction::register('echo', EchoComponent::class);
        OWebsocket::handleMessage('{"action":"echo","data":[]}');
        OWebsocket::handleMessage('{"action":"echo","data":{}}');
        self::assertSame([
            ['status' => 'error', 'error' => 'bad_request'],
            ['status' => 'ok', 'data' => []],
        ], array_map(static fn (string $message): array => json_decode($message, true, 512, JSON_THROW_ON_ERROR), $connection->messages));
    }

    /**
     * Reject scalar roots, array roots and scalar data, even when valid JSON.
     * @return void
     */
    public function testEnvelopeRequiresObjectsAtRootAndData(): void {
        foreach (['[]', '[{"action":"echo","data":{}}]', 'null', 'true', '123', '"echo"',
            '{"action":"echo","data":false}', '{"action":"echo","data":3}',
            '{"action":"echo","data":"{}"}', '{"action":"echo","data":[{}]}'] as $message) {
            self::assertSame(OWebsocketError::BadRequest, OWebsocketMessageEnvelope::parse($message, 64), $message);
        }
    }

    /**
     * Keep nested values in the existing associative PHP representation.
     * Action trimming and extra envelope fields remain backward compatible.
     * @return void
     */
    public function testNestedParametersPreserveOfwArrayContract(): void {
        $connection = $this->connect(1);
        OWebsocketAction::register('echo', EchoComponent::class);
        OWebsocket::handleMessage('{"action":" echo ","data":{"items":[{"id":1,"active":true},null,2.5],"empty":{},"list":[],"nested":{"0":"value"},"01":"named"},"request_id":"fixture"}');
        self::assertSame(['status' => 'ok', 'data' => [
            'items' => [['id' => 1, 'active' => true], null, 2.5],
            'empty' => [], 'list' => [], 'nested' => ['value'], '01' => 'named',
        ]], json_decode($connection->messages[0], true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Reject integer parameter keys before consulting the protected action validator.
     * Nested integer keys are legal; only ORequest's top-level parameters must be named.
     * @return void
     */
    public function testNumericParameterKeysRejectedBeforeValidation(): void {
        $connection = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        $calls = 0;
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls): array {
            $calls++;
            return ['id' => 7];
        });
        OWebsocketAction::register('private', EchoComponent::class, true);
        foreach (['{"action":"private","data":{"0":"value"}}',
            '{"action":"private","data":{"name":"value","-1":true}}',
            '{"action":"private","data":{"\\u0030":1}}'] as $message) {
            OWebsocket::handleMessage($message);
        }
        self::assertSame(0, $calls);
        self::assertCount(3, $connection->messages);
        foreach ($connection->messages as $response) {
            self::assertSame(['status' => 'error', 'error' => 'bad_request'], json_decode($response, true, 512, JSON_THROW_ON_ERROR));
        }
        OWebsocket::handleMessage('{"action":"private","data":{"nested":{"0":1}}}');
        self::assertSame(1, $calls);
        self::assertSame(['status' => 'ok', 'data' => ['nested' => [1]]], json_decode($connection->messages[3], true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Treat malformed encodings and trailing or incomplete JSON as decoder errors.
     * @return void
     */
    public function testMalformedJsonAndUtf8AreRejected(): void {
        foreach (['', '{', '{}{}', '{"action":"echo","data":{},}',
            '{"action":"echo","data":{"name":"\\uD800"}}',
            '{"action":"echo","data":{"name":"' . "\xFF" . '"}}'] as $message) {
            self::assertSame(OWebsocketError::InvalidJson, OWebsocketMessageEnvelope::parse($message, 64));
        }
    }

    /**
     * Check the default depth boundary through the public dispatcher.
     * The PHP depth argument includes a final decoder level beyond containers.
     * @return void
     */
    public function testDefaultDepthBoundary(): void {
        $connection = $this->connect(1);
        OWebsocketAction::register('echo', EchoComponent::class);
        foreach ([61, 62] as $levels) {
            OWebsocket::handleMessage('{"action":"echo","data":{"nested":' . str_repeat('[', $levels) . '0' . str_repeat(']', $levels) . '}}');
        }
        self::assertSame('ok', json_decode($connection->messages[0], true, 512, JSON_THROW_ON_ERROR)['status']);
        self::assertSame(['status' => 'error', 'error' => 'invalid_json'], json_decode($connection->messages[1], true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Reject invalid configured decoder depths rather than coercing values.
     * @return void
     */
    public function testJsonDepthConfiguration(): void {
        self::assertSame(64, OWebsocketMessageEnvelope::depthFromConfig([]));
        self::assertSame(3, OWebsocketMessageEnvelope::depthFromConfig(['max_json_depth' => 3]));
        self::assertSame(512, OWebsocketMessageEnvelope::depthFromConfig(['max_json_depth' => 512]));
        foreach ([0, 2, -1, 513, 64.0, '64', true, null, []] as $value) {
            $rejected = false;
            try {
                OWebsocketMessageEnvelope::depthFromConfig(['max_json_depth' => $value]);
            } catch (InvalidArgumentException) {
                $rejected = true;
            }
            self::assertTrue($rejected, 'Invalid max_json_depth: ' . var_export($value, true));
        }
    }

    /**
     * A configured lower decoder depth still accepts the minimal envelope.
     * General outbound JSON validation retains its independent existing contract.
     * @return void
     */
    public function testConfiguredDepthAndGeneralJsonValidationAreIndependent(): void {
        $depth = OWebsocketMessageEnvelope::depthFromConfig(['max_json_depth' => 3]);
        self::assertSame(['action' => 'echo', 'data' => []], OWebsocketMessageEnvelope::parse('{"action":"echo","data":{}}', $depth));
        $message = '{"action":"echo","data":{"list":[]}}';
        self::assertSame(OWebsocketError::InvalidJson, OWebsocketMessageEnvelope::parse($message, $depth));
        self::assertTrue(OWebsocket::isValidJson($message));
        self::assertTrue(OWebsocket::isValidJson('[]'));
    }

    /**
     * Return the standard error for an unregistered action.
     *
     * @return void
     */
    public function testUnknownAction(): void {
        $connection = $this->connect(1);
        OWebsocket::handleMessage('{"action":"missing","data":{}}');
        self::assertSame(['status' => 'error', 'error' => 'unknown_action'], json_decode($connection->messages[0], true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Build an OFW request and dispatch a public action without authentication.
     *
     * @return void
     */
    public function testDispatchPublicAction(): void {
        $connection = $this->connect(1);
        OWebsocketAction::register('echo', EchoComponent::class);
        OWebsocket::handleMessage('{"action":"echo","data":{"name":"test","number":42}}');
        self::assertCount(1, $connection->messages);
        self::assertSame(['status' => 'ok', 'data' => ['name' => 'test', 'number' => 42]], json_decode($connection->messages[0], true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Verify the public request factory with actual installed OFW.
     *
     * @return void
     */
    public function testCreateRequest(): void {
        $request = OWebsocket::createRequest(['count' => 3]);
        self::assertSame('WS', $request->getMethod());
        self::assertSame([], $request->getHeaders());
        self::assertSame(['count' => 3], $request->getParams());
    }

    /**
     * Reject a protected action without an associated user.
     *
     * @return void
     */
    public function testUnauthorizedWithoutLogin(): void {
        $connection = $this->connect(1);
        OWebsocketAction::register('private', EchoComponent::class, true);
        OWebsocket::handleMessage('{"action":"private","data":{}}');
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'], json_decode($connection->messages[0], true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Accept valid validator results and reject invalid results.
     *
     * @return void
     */
    public function testValidateToken(): void {
        self::assertNull(OWebsocket::validateToken('fixture-token'));
        OWebsocket::setValidateMethod(static fn (string $token): mixed => match ($token) {
            'valid' => ['id' => 7],
            'missing-id' => ['name' => 'test'],
            'wrong-type' => false,
            default => null,
        });
        self::assertSame(['id' => 7], OWebsocket::validateToken('valid'));
        self::assertNull(OWebsocket::validateToken('missing-id'));
        self::assertNull(OWebsocket::validateToken('wrong-type'));
        self::assertNull(OWebsocket::validateToken('invalid'));
    }

    /**
     * Dispatch a protected action after successful authentication.
     *
     * @return void
     */
    public function testProtectedAction(): void {
        $connection = $this->connect(1);
        OWebsocket::setValidateMethod(static fn (string $token): ?array => $token === 'valid' ? ['id' => 7] : null);
        OWebsocket::setUserData(7, 'valid');
        OWebsocketAction::register('private', EchoComponent::class, true);
        OWebsocket::handleMessage('{"action":"private","data":{"value":1}}');
        self::assertSame(['status' => 'ok', 'data' => ['value' => 1]], json_decode($connection->messages[0], true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Reject a protected action with an invalid token.
     *
     * @return void
     */
    public function testRejectInvalidToken(): void {
        $connection = $this->connect(1);
        OWebsocket::setValidateMethod(static fn (string $token): ?array => null);
        OWebsocket::setUserData(7, 'expired');
        OWebsocketAction::register('private', EchoComponent::class, true);
        OWebsocket::handleMessage('{"action":"private","data":{}}');
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'], json_decode($connection->messages[0], true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Reject a component response that is not valid JSON.
     *
     * @return void
     */
    public function testInvalidComponentResponse(): void {
        $connection = $this->connect(1);
        OWebsocketAction::register('invalid', InvalidResponseComponent::class);
        OWebsocket::handleMessage('{"action":"invalid","data":{}}');
        self::assertSame(['status' => 'error', 'error' => 'invalid_response'], json_decode($connection->messages[0], true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Return a generic server error when a component throws.
     *
     * @return void
     */
    public function testComponentException(): void {
        $connection = $this->connect(1);
        OWebsocketAction::register('throw', ThrowingComponent::class);
        OWebsocket::handleMessage('{"action":"throw","data":{}}');
        self::assertSame(['status' => 'error', 'error' => 'server_error'], json_decode($connection->messages[0], true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Preserve standard error codes of version 1.0.1.
     *
     * @return void
     */
    public function testErrorCodes(): void {
        self::assertSame(['invalid_json', 'bad_request', 'unknown_action', 'unauthorized', 'invalid_response', 'server_error'], array_map(static fn (OWebsocketError $error): string => $error->value, OWebsocketError::cases()));
    }
}
