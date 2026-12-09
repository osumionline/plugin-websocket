<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** Isolate the static state of the unmodified 1.0.1 implementation. */
abstract class WebsocketTestCase extends TestCase {
    /**
     * Reset state before each test.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetWebsocket();
    }

    /**
     * Reset state after each test, including failures.
     *
     * @return void
     */
    protected function tearDown(): void {
        $this->resetWebsocket();
        parent::tearDown();
    }

    /**
     * Register a new in-memory connection and make it current.
     *
     * @param int|string $id Connection identifier.
     * @return MemoryConnection Registered connection.
     */
    protected function connect(int|string $id): MemoryConnection {
        $connection = new MemoryConnection($id);
        OWebsocket::addConnection($connection);
        OWebsocket::setCurrentConnectionId($id);
        return $connection;
    }

    /**
     * Clear static state without modifying production code.
     * This temporary test seam will be replaced by a supported reset API.
     *
     * @return void
     */
    private function resetWebsocket(): void {
        $timer_property = new ReflectionProperty(OWebsocket::class, 'timer_registry');
        $timer_property->getValue()?->detachLoop();
        $timer_property->setValue(null, null);
        foreach ([
            'lifecycle_registry' => null,
            'server' => null,
            'stopping' => false,
            'validate_method' => null,
            'connections' => [],
            'connection_objects' => [],
            'users' => [],
            'current_connection_id' => null,
            'debug' => false,
        ] as $name => $value) {
            (new ReflectionProperty(OWebsocket::class, $name))->setValue(null, $value);
        }
        OWebsocketAction::clear();
    }
}
