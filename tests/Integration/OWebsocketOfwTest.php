<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Integration;

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Ofw\CounterComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Ofw\BrokenComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\MemoryConnection;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use RuntimeException;
use FilesystemIterator;

/** Integration against the installed OFW package, without network or database. */
final class OWebsocketOfwTest extends WebsocketTestCase {
    private ?string $root = null;
    private bool $hadCore = false;
    private mixed $previousCore = null;

    /**
     * Create an isolated application with a real OConfig instance.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->hadCore = array_key_exists('core', $GLOBALS);
        $this->previousCore = $GLOBALS['core'] ?? null;
        $this->root = sys_get_temp_dir() . '/ofw-websocket-' . bin2hex(random_bytes(12)) . '/';
        mkdir($this->root . 'src/Config', 0700, true);
        mkdir($this->root . 'src/Websocket', 0700, true);
        mkdir($this->root . 'ofw/logs', 0700, true);
        file_put_contents($this->root . 'src/Config/Config.json', json_encode([
            'name' => 'WebsocketFixture',
            'log' => ['name' => 'websocket-fixture'],
            'plugins' => ['websocket' => ['host' => 'localhost', 'port' => 8080, 'path' => '/fixture', 'debug' => false]],
        ], JSON_THROW_ON_ERROR));
        copy(__DIR__ . '/../Fixtures/Ofw/actions.php', $this->root . 'src/Websocket/actions.php');
        // Supply only the global dependency consumed by this integration slice.
        $GLOBALS['core'] = (object) ['config' => new OConfig($this->root)];
    }

    /**
     * Restore the global and remove only this test's temporary files.
     *
     * @return void
     */
    protected function tearDown(): void {
        try {
            if ($this->hadCore) {
                $GLOBALS['core'] = $this->previousCore;
            } else {
                unset($GLOBALS['core']);
            }
            if ($this->root !== null && is_dir($this->root)) {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($iterator as $entry) {
                    if ($entry->isDir() && !$entry->isLink()) {
                        rmdir($entry->getPathname());
                    } else {
                        unlink($entry->getPathname());
                    }
                }
                rmdir($this->root);
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Read the actual plugin configuration without binding a socket.
     *
     * @return array<string, mixed> Configuration returned by the plugin.
     */
    private function pluginConfig(): array {
        return (new ReflectionMethod(OWebsocket::class, 'getPluginConfig'))->invoke(null);
    }

    /**
     * Decode a captured JSON response.
     *
     * @param MemoryConnection $connection Connection double.
     * @param int $index Response index.
     * @return array<string, mixed> Response object.
     */
    private function response(MemoryConnection $connection, int $index = 0): array {
        self::assertArrayHasKey($index, $connection->messages);
        return json_decode($connection->messages[$index], true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Verify OConfig reads plugin configuration from the application's JSON.
     *
     * @return void
     */
    public function testReadsApplicationPluginConfiguration(): void {
        self::assertSame(['host' => 'localhost', 'port' => 8080, 'path' => '/fixture', 'debug' => false], $this->pluginConfig());
    }

    /**
     * An application with no plugin section uses an empty configuration.
     *
     * @return void
     */
    public function testMissingPluginConfiguration(): void {
        file_put_contents($this->root . 'src/Config/Config.json', '{}');
        $GLOBALS['core']->config = new OConfig($this->root);
        self::assertSame([], $this->pluginConfig());
    }

    /**
     * Load real action definitions from the configured application directory.
     *
     * @return void
     */
    public function testLoadsActionsFromApplicationDirectory(): void {
        OWebsocket::loadActions();
        self::assertSame(['counter', 'private-counter', 'broken'], array_keys(OWebsocketAction::getAll()));
        self::assertSame(CounterComponent::class, OWebsocketAction::get('counter')['component_class']);
        self::assertFalse(OWebsocketAction::get('counter')['protected']);
        self::assertTrue(OWebsocketAction::get('private-counter')['protected']);
    }

    /**
     * Repeated loading of the same file does not register duplicate actions.
     *
     * @return void
     */
    public function testLoadingSameActionsTwice(): void {
        OWebsocket::loadActions();
        $actions = OWebsocketAction::getAll();
        OWebsocket::loadActions();
        self::assertSame($actions, OWebsocketAction::getAll());
    }

    /**
     * Missing action files produce a diagnostic exception.
     *
     * @return void
     */
    public function testMissingActionsFile(): void {
        unlink($this->root . 'src/Websocket/actions.php');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Websocket actions file not found:');
        OWebsocket::loadActions();
    }

    /**
     * Dispatch through a native OFW component and render its JSON template.
     *
     * @return void
     */
    public function testRendersRealComponent(): void {
        OWebsocket::loadActions();
        $connection = $this->connect(1);
        OWebsocket::handleMessage('{"action":"counter","data":{"number":42}}');
        self::assertCount(1, $connection->messages);
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 42, 'userId' => 0], $this->response($connection));
    }

    /**
     * Each dispatch gets a fresh component and request, even on one socket.
     *
     * @return void
     */
    public function testDoesNotReuseComponentOrRequest(): void {
        OWebsocket::loadActions();
        $connection = $this->connect(1);
        OWebsocket::handleMessage('{"action":"counter","data":{"number":42}}');
        OWebsocket::handleMessage('{"action":"counter","data":{}}');
        self::assertCount(2, $connection->messages);
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 42, 'userId' => 0], $this->response($connection));
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 0, 'userId' => 0], $this->response($connection, 1));
    }

    /**
     * Protected components see the correct identity when switching sockets.
     *
     * @return void
     */
    public function testProtectedComponentUsesCurrentIdentity(): void {
        OWebsocket::loadActions();
        OWebsocket::setValidateMethod(static fn (string $token): ?array => match ($token) {
            'fixture-a' => ['id' => 7],
            'fixture-b' => ['id' => 8],
            default => null,
        });
        $first = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-a');
        $second = $this->connect(2);
        OWebsocket::setUserData(8, 'fixture-b');
        OWebsocket::handleMessage('{"action":"private-counter","data":{"number":20}}');
        OWebsocket::setCurrentConnectionId(1);
        OWebsocket::handleMessage('{"action":"private-counter","data":{"number":10}}');
        self::assertCount(1, $first->messages);
        self::assertCount(1, $second->messages);
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 10, 'userId' => 7], $this->response($first));
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 20, 'userId' => 8], $this->response($second));
    }

    /**
     * Reject anonymous access to a protected native component.
     *
     * @return void
     */
    public function testProtectedComponentRejectsAnonymousConnection(): void {
        OWebsocket::loadActions();
        $connection = $this->connect(1);
        OWebsocket::handleMessage('{"action":"private-counter","data":{}}');
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'], $this->response($connection));
    }

    /**
     * A component exception is generic to the client and does not prevent
     * the next request from being processed.
     *
     * @return void
     */
    public function testRecoversAfterRealComponentException(): void {
        OWebsocket::loadActions();
        $connection = $this->connect(1);
        OWebsocket::handleMessage('{"action":"broken","data":{}}');
        OWebsocket::handleMessage('{"action":"counter","data":{"number":5}}');
        self::assertCount(2, $connection->messages);
        self::assertSame(['status' => 'error', 'error' => 'server_error'], $this->response($connection));
        self::assertSame(['status' => 'ok', 'calls' => 1, 'number' => 5, 'userId' => 0], $this->response($connection, 1));
    }

    /**
     * Exercise the native renderer directly so constructor or template errors
     * are reported by PHPUnit instead of being masked by server_error.
     *
     * @return void
     */
    public function testNativeRendererDirectly(): void {
        $component = new CounterComponent();
        $request = OWebsocket::createRequest(['number' => 42]);
        $response = $component->render($request);
        self::assertIsString($response);
        self::assertSame(
            ['status' => 'ok', 'calls' => 1, 'number' => 42, 'userId' => 0],
            json_decode($response, true, 512, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Confirm the intentionally failing fixture reaches run(), rather than
     * failing during initialization or template lookup.
     *
     * @return void
     */
    public function testBrokenFixtureThrowsIntendedException(): void {
        $component = new BrokenComponent();
        $request = OWebsocket::createRequest([]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('fixture-private-error');
        $component->render($request);
    }
}
