<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use InvalidArgumentException;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\EchoComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\InvalidResponseComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\MemoryConnection;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\ThrowingComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;

/** Optional native dispatcher correlation without changing the existing application envelope. */
final class OWebsocketErrorCorrelationTest extends WebsocketTestCase {
    /**
     * Register deterministic actions for the native error paths.
     * @return void
     */
    private function registerActions(): void {
        OWebsocketAction::register('echo', EchoComponent::class);
        OWebsocketAction::register('private', EchoComponent::class, true);
        OWebsocketAction::register('invalid', InvalidResponseComponent::class);
        OWebsocketAction::register('throws', ThrowingComponent::class);
    }

    /**
     * Correlation defaults to disabled, and can be disabled again.
     * @return void
     */
    public function testDefaultAndDisabledErrorFormat(): void {
        $connection = $this->connect(1);
        $message = '{"action":"missing","data":{"requestId":"abc"}}';
        OWebsocket::handleMessage($message);
        OWebsocket::setErrorCorrelation(['data', 'requestId']);
        OWebsocket::handleMessage($message);
        OWebsocket::setErrorCorrelation(null);
        OWebsocket::handleMessage($message);
        self::assertSame([
            '{"status":"error","error":"unknown_action"}',
            '{"status":"error","error":"unknown_action","meta":{"requestId":"abc"}}',
            '{"status":"error","error":"unknown_action"}',
        ], $connection->messages);
    }

    /**
     * Cover every native code, with malformed JSON deliberately uncorrelated.
     * @return void
     */
    public function testEveryDispatcherError(): void {
        $connection = $this->connect(1);
        $this->registerActions();
        OWebsocket::setErrorCorrelation(['data', 'requestId']);
        foreach (['bad_request' => '{"data":{"requestId":"a"}}',
            'unknown_action' => '{"action":"missing","data":{"requestId":"a"}}',
            'unauthorized' => '{"action":"private","data":{"requestId":"a"}}',
            'invalid_response' => '{"action":"invalid","data":{"requestId":"a"}}',
            'server_error' => '{"action":"throws","data":{"requestId":"a","secret":"private-fixture"}}'] as $error => $message) {
            OWebsocket::handleMessage($message);
            self::assertSame(['status' => 'error', 'error' => $error, 'meta' => ['requestId' => 'a']],
                json_decode($connection->messages[array_key_last($connection->messages)], true, 512, JSON_THROW_ON_ERROR));
        }
        OWebsocket::handleMessage('{"data":{"requestId":"a"}');
        self::assertSame('{"status":"error","error":"invalid_json"}', $connection->messages[5]);
        self::assertStringNotContainsString('private-fixture', json_encode($this->logs, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('internal fixture failure', json_encode($this->logs, JSON_THROW_ON_ERROR));
    }

    /**
     * Extract root IDs and nested object paths exactly; never coerce numbers or traverse arrays.
     * @return void
     */
    public function testExactConfiguredObjectPath(): void {
        $connection = $this->connect(1);
        OWebsocket::setErrorCorrelation(['id']);
        OWebsocket::handleMessage('{"action":"missing","data":{},"id":"root:1"}');
        OWebsocket::setErrorCorrelation(['data', 'nested.key', '0']);
        OWebsocket::handleMessage('{"action":"missing","data":{"nested.key":{"0":"nested-1"}}}');
        OWebsocket::handleMessage('{"action":"missing","data":{"nested.key":["nested-1"]}}');
        self::assertSame([
            '{"status":"error","error":"unknown_action","meta":{"requestId":"root:1"}}',
            '{"status":"error","error":"unknown_action","meta":{"requestId":"nested-1"}}',
            '{"status":"error","error":"unknown_action"}',
        ], $connection->messages);
    }

    /**
     * Reflect only a bounded ASCII identifier; no arbitrary values or conversion.
     * @return void
     */
    public function testMissingInvalidAndOversizeIdentifiers(): void {
        $connection = $this->connect(1);
        OWebsocket::setErrorCorrelation(['data', 'requestId'], 4);
        $values = [null, true, false, 1, [], (object) [], '', 'abcde', ' a', 'a ', 'a/b', "a\n", 'é', '_a'];
        foreach ($values as $value) {
            OWebsocket::handleMessage(json_encode(['action' => 'missing', 'data' => ['requestId' => $value]], JSON_THROW_ON_ERROR));
        }
        OWebsocket::handleMessage('{"action":"missing","data":{}}');
        self::assertSame(array_fill(0, count($values) + 1, '{"status":"error","error":"unknown_action"}'), $connection->messages);
        OWebsocket::handleMessage('{"action":"missing","data":{"requestId":"A.-1"}}');
        self::assertSame('{"status":"error","error":"unknown_action","meta":{"requestId":"A.-1"}}', $connection->messages[array_key_last($connection->messages)]);
    }

    /**
     * Any duplicate suppresses correlation, including equal values or unrelated nested names.
     * Legacy dispatch still uses the last decoded value until strict mode is enabled later.
     * @return void
     */
    public function testDuplicateNamesNeverProduceCorrelation(): void {
        $connection = $this->connect(1);
        OWebsocket::setErrorCorrelation(['data', 'requestId']);
        foreach (['{"action":"missing","data":{"requestId":"a","requestId":"a"}}',
            '{"action":"missing","data":{"requestId":"a","\u0072equestId":"b"}}',
            '{"action":"missing","data":{"requestId":"a"},"\u0064ata":{"requestId":"b"}}',
            '{"action":"missing","data":{"requestId":"a","items":[{"x":1,"x":2}]}}'] as $message) {
            OWebsocket::handleMessage($message);
        }
        self::assertSame(array_fill(0, 4, '{"status":"error","error":"unknown_action"}'), $connection->messages);
        OWebsocketAction::register('echo', EchoComponent::class);
        OWebsocket::handleMessage('{"action":"echo","data":{"requestId":"a","requestId":"b"}}');
        self::assertSame('{"status":"ok","data":{"requestId":"b"}}', $connection->messages[4]);
    }

    /**
     * Budget failures suppress metadata but do not change the dispatcher's native error code.
     * @return void
     */
    public function testAnalysisBudgetFallback(): void {
        $connection = $this->connect(1);
        OWebsocket::setErrorCorrelation(['data', 'requestId']);
        OWebsocket::handleMessage('{"action":"missing","data":{"requestId":"a","large":"' . str_repeat('x', 65536) . '"}}');
        OWebsocket::handleMessage('{"action":"missing","data":{"requestId":"b"}}');
        self::assertSame([
            '{"status":"error","error":"unknown_action"}',
            '{"status":"error","error":"unknown_action","meta":{"requestId":"b"}}',
        ], $connection->messages);
    }

    /**
     * Policy inputs are validated atomically and detached from caller-owned references.
     * @return void
     */
    public function testInvalidPolicyDoesNotReplacePreviousPolicy(): void {
        $connection = $this->connect(1);
        $name = 'requestId';
        $path = ['data', &$name];
        OWebsocket::setErrorCorrelation($path);
        $name = 'token';
        foreach ([[[], 64], [['data' => 'requestId'], 64], [[1], 64], [[''], 64], [[str_repeat('x',129)],64],
            [array_fill(0, 9, 'x'), 64], [["\xFF"], 64], [['id'], 0], [['id'], 129]] as [$invalid, $length]) {
            try {
                OWebsocket::setErrorCorrelation($invalid, $length);
                self::fail('Invalid correlation policy accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringNotContainsString('requestId', $exception->getMessage());
            }
        }
        OWebsocket::handleMessage('{"action":"missing","data":{"requestId":"good","token":"secret"}}');
        self::assertSame(['{"status":"error","error":"unknown_action","meta":{"requestId":"good"}}'], $connection->messages);
    }

    /**
     * Reentrant dispatches on different sockets do not share request identifiers.
     * @return void
     */
    public function testNestedDispatchDoesNotLeakCorrelation(): void {
        $first = $this->connect(1);
        $second = $this->connect(2);
        $this->registerActions();
        OWebsocket::setErrorCorrelation(['data', 'requestId']);
        OWebsocket::setCurrentConnectionId(1);
        OWebsocket::setUserData(7, 'fixture-a');
        OWebsocket::setValidateMethod(static function (string $token) use ($second): ?array {
            OWebsocket::withConnectionContext($second, static function (): void {
                OWebsocket::handleMessage('{"action":"missing","data":{"requestId":"inner"}}');
            });
            return null;
        });
        OWebsocket::handleMessage('{"action":"private","data":{"requestId":"outer"}}');
        self::assertSame(['{"status":"error","error":"unauthorized","meta":{"requestId":"outer"}}'], $first->messages);
        self::assertSame(['{"status":"error","error":"unknown_action","meta":{"requestId":"inner"}}'], $second->messages);
    }

    /**
     * Never deliver an error to a replacement socket when the validator revokes the sender.
     * @return void
     */
    public function testRevokedSenderCannotLeakErrorToReplacement(): void {
        $first = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-a');
        OWebsocketAction::register('private', EchoComponent::class, true);
        OWebsocket::setErrorCorrelation(['data', 'requestId']);
        $replacement = new MemoryConnection(1);
        OWebsocket::setValidateMethod(static function (string $token) use ($replacement): ?array {
            OWebsocket::revokeConnection(1);
            OWebsocket::addConnection($replacement);
            OWebsocket::setCurrentConnectionId(1);
            return null;
        });
        OWebsocket::handleMessage('{"action":"private","data":{"requestId":"old"}}');
        self::assertSame([], $first->messages);
        self::assertSame([], $replacement->messages);
    }

    /**
     * An early error cannot follow a logger-induced replacement of its sender.
     * @return void
     */
    public function testEarlyErrorKeepsOriginalSocketIdentity(): void {
        $first = $this->connect(1);
        $replacement = new MemoryConnection(1);
        OWebsocket::setErrorCorrelation(['data', 'requestId']);
        (new \ReflectionProperty(OWebsocket::class, 'debug'))->setValue(null, true);
        OWebsocket::setLogger(static function (string $level, string $event, string $message) use ($replacement): void {
            if ($event === 'unknown_action') {
                OWebsocket::revokeConnection(1);
                OWebsocket::addConnection($replacement);
                OWebsocket::setCurrentConnectionId(1);
            }
        });
        OWebsocket::handleMessage('{"action":"missing","data":{"requestId":"old"}}');
        self::assertSame([], $first->messages);
        self::assertSame([], $replacement->messages);
    }

    /**
     * A policy change during dispatch applies only to subsequent requests.
     * @return void
     */
    public function testPolicySnapshotIsLocalToDispatch(): void {
        $connection = $this->connect(1);
        OWebsocketAction::register('private', EchoComponent::class, true);
        OWebsocket::setUserData(7, 'fixture-a');
        OWebsocket::setErrorCorrelation(['data', 'requestId']);
        OWebsocket::setValidateMethod(static function (string $token): ?array {
            OWebsocket::setErrorCorrelation(['id']);
            return null;
        });
        OWebsocket::handleMessage('{"action":"private","data":{"requestId":"original"},"id":"next"}');
        OWebsocket::handleMessage('{"action":"missing","data":{"requestId":"original"},"id":"next"}');
        self::assertSame([
            '{"status":"error","error":"unauthorized","meta":{"requestId":"original"}}',
            '{"status":"error","error":"unknown_action","meta":{"requestId":"next"}}',
        ], $connection->messages);
    }

    /**
     * Successful component responses are returned unchanged even with correlation enabled.
     * @return void
     */
    public function testSuccessIsUnmodified(): void {
        $connection = $this->connect(1);
        OWebsocket::setErrorCorrelation(['data', 'requestId']);
        OWebsocketAction::register('echo', EchoComponent::class);
        OWebsocket::handleMessage('{"action":"echo","data":{"requestId":"success","value":1}}');
        self::assertSame(['{"status":"ok","data":{"requestId":"success","value":1}}'], $connection->messages);
    }
}
