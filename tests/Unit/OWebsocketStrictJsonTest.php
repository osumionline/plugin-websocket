<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use InvalidArgumentException;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\OWebsocketJsonValue;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\EchoComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\OriginalJsonComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use Osumi\OsumiFramework\Web\ORequest;
use RuntimeException;

/** Regression and security coverage of the optional original JSON contract. */
final class OWebsocketStrictJsonTest extends WebsocketTestCase {
    /**
     * Reset probe references even after a failing assertion.
     * @return void
     */
    protected function tearDown(): void {
        OriginalJsonComponent::$last_request = null;
        OriginalJsonComponent::$probe = null;
        parent::tearDown();
    }

    /**
     * Legacy last-value semantics and parameters remain unchanged by default.
     * @return void
     */
    public function testOptInAndDisablePreserveLegacy(): void {
        $socket = $this->connect(1);
        OWebsocketAction::register('echo', EchoComponent::class);
        $message = '{"action":"echo","data":{"x":1,"x":2}}';
        OWebsocket::handleMessage($message);
        OWebsocket::setStrictJson(true);
        OWebsocket::handleMessage($message);
        OWebsocket::setStrictJson(false);
        OWebsocket::handleMessage($message);
        self::assertSame(['{"status":"ok","data":{"x":2}}', '{"status":"error","error":"bad_request"}',
            '{"status":"ok","data":{"x":2}}'], $socket->messages);
    }

    /**
     * Reject every ambiguous or malformed original before invoking any authentication or contract callback.
     * @return void
     */
    public function testRejectAmbiguityAndLimitsBeforeAuthentication(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-a');
        OWebsocketAction::register('private', EchoComponent::class, true);
        $calls = 0;
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls): array { $calls++; return ['id' => 7]; });
        OWebsocket::setStrictJson(true, static function (string $action, OWebsocketJsonValue $root) use (&$calls): bool { $calls++; return true; });
        OWebsocket::setErrorCorrelation(['data', 'requestId']);
        foreach ([
            '{"action":"private","data":{"requestId":"a","x":1,"\u0078":2}}',
            '{"action":"private","data":{"requestId":"a","items":[{"x":1,"x":2}]}}',
            '{"action":"private","data":{"requestId":"a"},"\u0064ata":{}}',
            '{"action":"private","data":{"requestId":"a","large":"' . str_repeat('x', 65536) . '"}}',
            '{"action":"private","data":{"requestId":"a","wide":[' . str_repeat('0,', 32765) . '0]}}',
            '{"action":"private","data":{"0":1}}',
        ] as $message) {
            OWebsocket::handleMessage($message);
        }
        foreach (['{"action":"private","data":{', '{"action":"private","data":{"x":"\uD800"}}',
            '{"action":"private","data":{"x":"' . "\xFF" . '"}}',
            '{"action":"private","data":{"x":' . str_repeat('[', 62) . '0' . str_repeat(']', 62) . '}}'] as $message) {
            OWebsocket::handleMessage($message);
        }
        self::assertSame(0, $calls);
        self::assertSame(array_merge(array_fill(0, 6, '{"status":"error","error":"bad_request"}'),
            array_fill(0, 4, '{"status":"error","error":"invalid_json"}')), $socket->messages);
    }

    /**
     * Access original types through the exact ORequest; clear the mapping after rendering.
     * @return void
     */
    public function testOriginalTypesAndViewLifetime(): void {
        $socket = $this->connect(1);
        OWebsocketAction::register('probe', OriginalJsonComponent::class);
        OWebsocket::setStrictJson(true);
        OriginalJsonComponent::$probe = static function (ORequest $request): void {
            $data = OWebsocket::getOriginalJson($request)?->getProperty('data');
            self::assertSame(['0', '01', '-1'], $data?->getProperty('nested')?->getPropertyNames());
            self::assertSame('number', $data?->getProperty('exponent')?->type->value);
            self::assertSame('1e9999', $data?->getProperty('exponent')?->getNumber());
            self::assertNull(OWebsocket::getOriginalJson(OWebsocket::createRequest([])));
        };
        OWebsocket::handleMessage('{"action":"probe","data":{"object":{},"list":[],"number":9223372036854775808,"string":"25","null":null,"boolean":false,"nested":{"0":1,"01":2,"-1":3},"exponent":1e9999}}');
        self::assertSame(['typed'=>true,'object'=>'object','list'=>'array','number'=>'9223372036854775808','string'=>'25','null'=>'null','boolean'=>false,'missing'=>true,'legacyEmpty'=>true], json_decode($socket->messages[0], true, 512, JSON_THROW_ON_ERROR));
        self::assertNull(OWebsocket::getOriginalJson(OriginalJsonComponent::$last_request));
        OriginalJsonComponent::$probe = null;
        OWebsocket::setStrictJson(false);
        OWebsocket::handleMessage('{"action":"probe","data":{}}');
        self::assertFalse(json_decode($socket->messages[1], true, 512, JSON_THROW_ON_ERROR)['typed']);
    }

    /**
     * Contract validation follows authentication; only the application decides allowed names.
     * @return void
     */
    public function testApplicationContractAndAuthenticationOrder(): void {
        $socket = $this->connect(1);
        OWebsocketAction::register('private', EchoComponent::class, true);
        $calls = [];
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls): array { $calls[] = 'auth'; return ['id'=>7]; });
        OWebsocket::setStrictJson(true, static function (string $action, OWebsocketJsonValue $root) use (&$calls): bool {
            self::assertNull(OWebsocket::getCurrentConnectionId());
            $calls[] = $action;
            return array_diff($root->getPropertyNames() ?? [], ['action', 'data']) === []
                && array_diff($root->getProperty('data')?->getPropertyNames() ?? [], ['requestId','value']) === []
                && $root->getProperty('data')?->getProperty('value')?->getBoolean() !== null;
        });
        OWebsocket::setErrorCorrelation(['data', 'requestId']);
        $valid = '{"action":"private","data":{"requestId":"a","value":false}}';
        OWebsocket::handleMessage($valid);
        self::assertSame([], $calls);
        OWebsocket::setUserData(7,'fixture-a');
        OWebsocket::handleMessage('{"action":"private","data":{"requestId":"b","value":1}}');
        OWebsocket::handleMessage('{"action":"private","data":{"requestId":"c","value":false},"extra":true}');
        OWebsocket::handleMessage($valid);
        self::assertSame(['auth','private','auth','private','auth','private'], $calls);
        self::assertSame([
            '{"status":"error","error":"unauthorized","meta":{"requestId":"a"}}',
            '{"status":"error","error":"bad_request","meta":{"requestId":"b"}}',
            '{"status":"error","error":"bad_request","meta":{"requestId":"c"}}',
            '{"status":"ok","data":{"requestId":"a","value":false}}',
        ], $socket->messages);
    }

    /**
     * Contract exceptions and invalid return types are sanitized technical errors.
     * @return void
     */
    public function testContractFailuresAndRecovery(): void {
        $socket = $this->connect(1);
        OWebsocketAction::register('echo', EchoComponent::class);
        OWebsocket::setErrorCorrelation(['data','requestId']);
        $message = '{"action":"echo","data":{"requestId":"a","secret":"private-fixture"}}';
        OWebsocket::setStrictJson(true, static fn (): bool => throw new RuntimeException('private-exception'));
        OWebsocket::handleMessage($message);
        OWebsocket::setStrictJson(true, static fn (): int => 1);
        OWebsocket::handleMessage($message);
        OWebsocket::setStrictJson(true);
        OWebsocket::handleMessage('{"action":"echo","data":{}}');
        self::assertSame(['{"status":"error","error":"server_error","meta":{"requestId":"a"}}',
            '{"status":"error","error":"server_error","meta":{"requestId":"a"}}', '{"status":"ok","data":[]}'], $socket->messages);
        $logs = json_encode($this->logs, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('private-fixture', $logs);
        self::assertStringNotContainsString('private-exception', $logs);
        self::assertSame(2, count(array_filter($this->logs, static fn (array $log): bool => $log['event'] === 'json_validator_failed')));
    }

    /**
     * The exact request mapping survives nested renders but does not leak after exceptions.
     * @return void
     */
    public function testNestedRenderAndExceptionCleanup(): void {
        $first = $this->connect(1);
        $second = $this->connect(2);
        OWebsocketAction::register('probe', OriginalJsonComponent::class);
        OWebsocket::setStrictJson(true);
        OWebsocket::setCurrentConnectionId(1);
        $outer = null;
        $inner = null;
        $inner_value = null;
        OriginalJsonComponent::$probe = static function (ORequest $request) use ($second, &$outer, &$inner, &$inner_value): void {
            $outer = $request;
            $root = OWebsocket::getOriginalJson($request);
            OriginalJsonComponent::$probe = static function (ORequest $request) use (&$inner, &$inner_value): void {
                $inner = $request;
                $inner_value = OWebsocket::getOriginalJson($request)?->getProperty('data')?->getProperty('string')?->getString();
                throw new RuntimeException('fixture-render-failure');
            };
            OWebsocket::withConnectionContext($second, static function (): void {
                OWebsocket::handleMessage('{"action":"probe","data":{"string":"inner"}}');
            });
            self::assertNull(OWebsocket::getOriginalJson($inner));
            self::assertSame($root, OWebsocket::getOriginalJson($request));
        };
        OWebsocket::handleMessage('{"action":"probe","data":{"string":"outer"}}');
        self::assertSame('inner', $inner_value);
        self::assertSame('outer', json_decode($first->messages[0], true, 512, JSON_THROW_ON_ERROR)['string']);
        self::assertSame(['{"status":"error","error":"server_error"}'], $second->messages);
        self::assertNull(OWebsocket::getOriginalJson($outer));
        self::assertNull(OWebsocket::getOriginalJson($inner));
    }

    /**
     * Contract reentry cannot recursively invoke the same callback.
     * @return void
     */
    public function testRecursiveContractAndReplacementFailClosed(): void {
        $first = $this->connect(1);
        $second = $this->connect(2);
        OWebsocket::setCurrentConnectionId(1);
        OWebsocketAction::register('echo', EchoComponent::class);
        $calls = 0;
        OWebsocket::setStrictJson(true, static function () use (&$calls, $second): bool {
            $calls++;
            OWebsocket::withConnectionContext($second, static function (): void { OWebsocket::handleMessage('{"action":"echo","data":{}}'); });
            return true;
        });
        OWebsocket::handleMessage('{"action":"echo","data":{}}');
        self::assertSame(1,$calls);
        self::assertSame(['{"status":"error","error":"server_error"}'],$second->messages);
        self::assertSame(['{"status":"ok","data":[]}'],$first->messages);
        $replacement = null;
        OWebsocket::setStrictJson(true, function () use (&$replacement): bool {
            OWebsocket::revokeConnection(1);
            $replacement = $this->connect(1);
            return true;
        });
        OWebsocket::handleMessage('{"action":"echo","data":{}}');
        self::assertSame([], $replacement->messages);
        self::assertCount(1, $first->messages);
    }

    /**
     * Correlation from the strict tree preserves all native error paths and ID constraints.
     * @return void
     */
    public function testStrictCorrelationForNativeErrors(): void {
        $socket = $this->connect(1);
        OWebsocketAction::register('invalid', \Osumi\OsumiFramework\Plugins\Tests\Fixtures\InvalidResponseComponent::class);
        OWebsocketAction::register('throws', \Osumi\OsumiFramework\Plugins\Tests\Fixtures\ThrowingComponent::class);
        OWebsocketAction::register('private', EchoComponent::class, true);
        OWebsocket::setStrictJson(true);
        OWebsocket::setErrorCorrelation(['data','id'], 4);
        foreach (['bad_request'=>'{"data":{"id":"a"}}',
            'unknown_action'=>'{"action":"missing","data":{"id":"a"}}',
            'unauthorized'=>'{"action":"private","data":{"id":"a"}}',
            'invalid_response'=>'{"action":"invalid","data":{"id":"a"}}',
            'server_error'=>'{"action":"throws","data":{"id":"a"}}'] as $error=>$message) {
            OWebsocket::handleMessage($message);
            self::assertSame(['status'=>'error','error'=>$error,'meta'=>['requestId'=>'a']],
                json_decode($socket->messages[array_key_last($socket->messages)], true, 512, JSON_THROW_ON_ERROR));
        }
        foreach (['{"action":"missing","data":{"id":1}}','{"action":"missing","data":{"id":"abcde"}}',
            '{"action":"missing","data":{"id":"a/b"}}','{"action":"missing","data":{"id":[]}}'] as $message) {
            OWebsocket::handleMessage($message);
            self::assertSame('{"status":"error","error":"unknown_action"}', $socket->messages[array_key_last($socket->messages)]);
        }
        OWebsocket::setErrorCorrelation(['data','nested','0']);
        OWebsocket::handleMessage('{"action":"missing","data":{"nested":{"0":"x"}}}');
        self::assertSame('{"status":"error","error":"unknown_action","meta":{"requestId":"x"}}', $socket->messages[9]);
    }

    /**
     * A policy update during authentication affects the next message, not the current snapshot.
     * @return void
     */
    public function testContractPolicySnapshot(): void {
        $socket = $this->connect(1);
        OWebsocketAction::register('private', EchoComponent::class, true);
        OWebsocket::setUserData(7, 'fixture-a');
        OWebsocket::setStrictJson(true, static fn (): bool => false);
        OWebsocket::setValidateMethod(static function (string $token): array {
            OWebsocket::setStrictJson(false);
            return ['id'=>7];
        });
        $message = '{"action":"private","data":{}}';
        OWebsocket::handleMessage($message);
        OWebsocket::handleMessage($message);
        self::assertSame(['{"status":"error","error":"bad_request"}','{"status":"ok","data":[]}'], $socket->messages);
    }

    /**
     * Invalid setup must not replace the active strict policy.
     * @return void
     */
    public function testInvalidConfigurationIsAtomic(): void {
        $socket = $this->connect(1);
        OWebsocketAction::register('echo', EchoComponent::class);
        OWebsocket::setStrictJson(true);
        try {
            OWebsocket::setStrictJson(false, static fn (): bool => true);
            self::fail('Validator accepted with strict mode disabled.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
        OWebsocket::handleMessage('{"action":"echo","data":{"x":1,"x":2}}');
        self::assertSame(['{"status":"error","error":"bad_request"}'], $socket->messages);
    }

    /**
     * Shape checks on the typed tree must preserve the native envelope contract,
     * including numeric keys, ignored fields, scalar roots and decoder boundaries.
     * @return void
     */
    public function testAnalyzedEnvelopeMatchesNativeEnvelope(): void {
        $cases = [
            'null', '[]', '1', 'true', '"read"', '{}',
            '{"action":"read"}', '{"action":null,"data":{}}',
            '{"action":true,"data":{}}', '{"action":" ","data":{}}',
            '{"action":"read","data":[]}', '{"action":"read","data":null}',
            '{"action":" read ","data":{},"extra":true}',
            '{"action":"read","data":{"0":1}}', '{"action":"read","data":{"-1":1}}',
            '{"action":"read","data":{"01":1,"+1":2,"nested":{"0":1},"object":{},"list":[]}}',
            '{"\u0061ction":"read","\u0064ata":{"name":"\uD83D\uDE80","value":null}}',
            '{"action":"read","data":{"big":9223372036854775808,"exponent":1e9999,"negativeZero":-0.0,"fraction":1.0}}',
            '{"action":"read","data":{"value":"\u0000"}}',
            '{"action":"read","data":{"a\u0000b":1}}',
            '{"action":"read","data":{"\u0000a":1}}',
            '{"action":"read","data":{},"ignored":{"\u0000":1}}',
            '{"action":false,"data":{},"ignored":[{"\u0000a":1}]}',
            '{"action":"read","data":{"literal":"\\u0000"}}',
            '{"action":"read","data":{"nested":' . str_repeat('[', 61) . '0' . str_repeat(']', 61) . '}}',
        ];
        foreach ($cases as $message) {
            $root = \Osumi\OsumiFramework\Plugins\OWebsocketJsonAnalyzer::analyze($message);
            self::assertInstanceOf(OWebsocketJsonValue::class, $root);
            self::assertSame(
                \Osumi\OsumiFramework\Plugins\OWebsocketMessageEnvelope::parse($message, 64),
                \Osumi\OsumiFramework\Plugins\OWebsocketMessageEnvelope::parseAnalyzed($message, 64, $root),
                $message
            );
        }
    }

    /**
     * Native object-decoder errors must not become correlated bad requests or
     * reach authentication, even when the offending name is outside data.
     * @return void
     */
    public function testAnalyzedEnvelopePreservesInvalidPropertyNameErrors(): void {
        $socket = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-a');
        OWebsocketAction::register('private', EchoComponent::class, true);
        $calls = 0;
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls): array {
            $calls++;
            return ['id' => 7];
        });
        OWebsocket::setStrictJson(true);
        OWebsocket::setErrorCorrelation(['data', 'requestId']);
        foreach ([
            '{"action":"private","data":{"requestId":"a","\u0000":1}}',
            '{"action":"private","data":{"requestId":"b"},"ignored":[{"\u0000x":true}]}',
            '{"action":false,"data":{"requestId":"c"},"ignored":{"\u0000":1}}',
        ] as $message) {
            OWebsocket::handleMessage($message);
        }
        self::assertSame(0, $calls);
        self::assertSame(array_fill(0, 3, '{"status":"error","error":"invalid_json"}'), $socket->messages);
        OWebsocket::handleMessage('{"action":"private","data":{"requestId":"d","value":"\u0000"}}');
        self::assertSame(1, $calls);
        self::assertSame('ok', json_decode($socket->messages[3], true, 512, JSON_THROW_ON_ERROR)['status']);
    }

}
