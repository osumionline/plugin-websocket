<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\OWebsocketLogger;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\EchoComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\ThrowingComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use ReflectionProperty;
use RuntimeException;

/** Tests for the public logging contract and credential-free diagnostics. */
final class OWebsocketLoggerTest extends WebsocketTestCase {
    /**
     * Debug output is opt-in; production errors reach the configured sink regardless.
     * @return void
     */
    public function testDebugIsOptInAndErrorsRemainVisible(): void {
        $socket = $this->connect(1);
        OWebsocketAction::register('guarded', ThrowingComponent::class);
        self::assertSame([], $this->logs);
        OWebsocket::handleMessage('{"action":"guarded","data":{}}');
        self::assertSame([['level' => 'error', 'event' => 'component_failed', 'message' => 'Server error while executing WebSocket action.']], $this->logs);
        self::assertSame(['status' => 'error', 'error' => 'server_error'], json_decode($socket->messages[0], true, 512, JSON_THROW_ON_ERROR));
        (new ReflectionProperty(OWebsocket::class, 'debug'))->setValue(null, true);
        OWebsocket::handleMessage('{"action":"unknown","data":{}}');
        self::assertSame('debug', $this->logs[1]['level']);
        self::assertSame('unknown_action', $this->logs[1]['event']);
    }

    /**
     * Arbitrary identifiers, action names, payloads and exception data never enter plugin logs.
     * @return void
     */
    public function testLogsExcludeUntrustedValues(): void {
        (new ReflectionProperty(OWebsocket::class, 'debug'))->setValue(null, true);
        $socket = $this->connect("private-connection\nFORGED");
        OWebsocket::setUserData('private-user', 'private-token', ['private' => 'private-metadata']);
        OWebsocket::setValidateMethod(static function (string $token): never { throw new RuntimeException('private-exception'); });
        OWebsocket::isAuthenticated();
        OWebsocket::handleMessage(json_encode(['action' => "private-action\nFORGED", 'data' => ['value' => 'private-payload']], JSON_THROW_ON_ERROR));
        OWebsocket::revokeConnection($socket->resourceId);
        $output = json_encode($this->logs, JSON_THROW_ON_ERROR);
        foreach (['private-connection', 'private-user', 'private-token', 'private-metadata', 'private-exception', 'private-action', 'private-payload', 'FORGED'] as $secret) {
            self::assertStringNotContainsString($secret, $output);
        }
        self::assertTrue(in_array('validator_failed', array_column($this->logs, 'event'), true));
        self::assertTrue(in_array('unknown_action', array_column($this->logs, 'event'), true));
    }

    /**
     * Custom observers never inherit the caller's implicit socket context.
     * @return void
     */
    public function testLoggerRunsOutsideConnectionContext(): void {
        $socket = $this->connect(5);
        $seen = [];
        OWebsocket::setLogger(static function (string $level, string $event, string $message) use (&$seen): void {
            $seen[] = [OWebsocket::getCurrentConnectionId(), OWebsocket::getUserData(), $event];
        });
        OWebsocket::setUserData(7, 'token');
        OWebsocket::setValidateMethod(static function (string $token): never { throw new RuntimeException('private'); });
        self::assertFalse(OWebsocket::isAuthenticated());
        self::assertSame([[null, null, 'validator_failed']], $seen);
        self::assertSame(5, OWebsocket::getCurrentConnectionId());
        self::assertSame(7, OWebsocket::getUserData()['id']);
        self::assertSame([], $socket->messages);
    }

    /**
     * Sink failures fall back safely, restore context and do not break dispatch.
     * @return void
     */
    public function testThrowingLoggerFallsBackWithoutLeakingDetails(): void {
        $socket = $this->connect(1);
        OWebsocketAction::register('broken', ThrowingComponent::class);
        OWebsocketAction::register('echo', EchoComponent::class);
        $log = tempnam(sys_get_temp_dir(), 'ws-log-fallback-');
        self::assertIsString($log);
        $previous = ini_get('error_log');
        try {
            ini_set('error_log', $log);
            OWebsocket::setLogger(static function (): never { throw new \Error('private-logger-secret'); });
            OWebsocket::handleMessage('{"action":"broken","data":{}}');
            OWebsocket::handleMessage('{"action":"echo","data":{}}');
            self::assertSame('server_error', json_decode($socket->messages[0], true, 512, JSON_THROW_ON_ERROR)['error']);
            self::assertSame('ok', json_decode($socket->messages[1], true, 512, JSON_THROW_ON_ERROR)['status']);
            self::assertSame(1, OWebsocket::getCurrentConnectionId());
            $contents = (string) file_get_contents($log);
            self::assertStringContainsString('Custom logger failed.', $contents);
            self::assertStringContainsString('Server error while executing WebSocket action.', $contents);
            self::assertStringNotContainsString('private-logger-secret', $contents);
            OWebsocket::setLogger(null);
            OWebsocket::handleMessage('{"action":"broken","data":{}}');
            self::assertSame(1, substr_count((string) file_get_contents($log), 'Custom logger failed.'));
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
    }

    /**
     * Recursive sink calls cannot recurse forever or leave the sink disabled.
     * @return void
     */
    public function testRecursiveLoggingIsBounded(): void {
        $seen = [];
        OWebsocket::setLogger(static function (string $level, string $event, string $message) use (&$seen): void {
            $seen[] = $event;
            OWebsocketLogger::write('error', 'nested', 'Nested fixture event.');
        });
        OWebsocketLogger::write('error', 'first', 'First fixture event.');
        OWebsocketLogger::write('error', 'second', 'Second fixture event.');
        self::assertSame(['first', 'second'], $seen);
    }

    /**
     * Aggregate counts contain no identifiers and never invoke the validator.
     * @return void
     */
    public function testDiagnosticsAreAggregateAndDoNotValidate(): void {
        $first = $this->connect('secret-id');
        OWebsocket::setUserData('secret-user', 'secret-token');
        $this->connect(2);
        OWebsocket::setUserData('secret-user', 'secret-other-token');
        $this->connect(3);
        $timer = OWebsocket::addTimer(60, static function (): void {});
        OWebsocketAction::register('secret-action', EchoComponent::class);
        $calls = 0;
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls): ?array { $calls++; return null; });
        self::assertSame([
            'running' => false, 'stopping' => false, 'connections' => 3,
            'associated_connections' => 2, 'users' => 1, 'actions' => 1, 'timers' => 1,
            'tcp_connections' => 0, 'upgraded_connections' => 0, 'awaiting_first_validation' => 0,
            'channels' => 0, 'channel_memberships' => 0,
        ], OWebsocket::getDiagnostics());
        self::assertStringNotContainsString('secret-', json_encode(OWebsocket::getDiagnostics(), JSON_THROW_ON_ERROR));
        OWebsocket::revokeConnection($first->resourceId);
        OWebsocket::cancelTimer($timer);
        self::assertSame(2, OWebsocket::getDiagnostics()['connections']);
        self::assertSame(1, OWebsocket::getDiagnostics()['associated_connections']);
        self::assertSame(0, OWebsocket::getDiagnostics()['timers']);
        self::assertSame(0, $calls);
    }
}
