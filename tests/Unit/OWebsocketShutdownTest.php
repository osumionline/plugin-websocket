<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;

/** Server lifecycle while idle. */
final class OWebsocketShutdownTest extends WebsocketTestCase {
    /**
     * Stopping while idle does not start a loop or discard pre-start timers.
     * @return void
     */
    public function testStopWhileIdleDoesNotDiscardPendingTimers(): void {
        $id = OWebsocket::addTimer(10, static function (): void {});
        self::assertFalse(OWebsocket::isRunning());
        self::assertFalse(OWebsocket::stop());
        self::assertTrue(OWebsocket::hasTimer($id));
    }
}
