<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** Isolate process-local state and capture plugin-owned diagnostics. */
abstract class WebsocketTestCase extends TestCase {
    /** @var list<array{level:string,event:string,message:string}> */
    protected array $logs = [];

    /**
     * Reset state before each test.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetWebsocket();
        $this->logs = [];
        OWebsocket::setLogger(function (string $level, string $event, string $message): void {
            $this->logs[] = ['level' => $level, 'event' => $event, 'message' => $message];
        });
    }

    /**
     * Reset state after each test, including failures.
     *
     * @return void
     */
    protected function tearDown(): void {
        try {
            $this->resetWebsocket();
        } finally {
            OWebsocket::setLogger(null);
            parent::tearDown();
        }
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
        OWebsocket::setErrorCorrelation(null);
        OWebsocket::setStrictJson(false);
        $timer_property = new ReflectionProperty(OWebsocket::class, 'timer_registry');
        $timer_property->getValue()?->detachLoop();
        $timer_property->setValue(null, null);
        foreach ([
            'lifecycle_registry' => null,
            'channel_registry' => null,
            'channel_authorizer' => null,
            'contextual_channel_authorizer' => false,
            'contextual_distribution_active' => false,
            'authorizing_channel' => false,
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
