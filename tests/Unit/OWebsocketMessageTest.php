<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\OWebsocketError;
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
     * Reject missing, invalid or empty action and non-object nonempty data.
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
