<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketKeepAliveLoop;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use React\EventLoop\StreamSelectLoop;

/** Server lifecycle and ownership of internal keepalive timers. */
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

    /**
     * The keepalive adapter cancels its own periodic and one-shot timers only.
     * @return void
     */
    public function testKeepAliveAdapterCancelsOnlyOwnedTimers(): void {
        $loop = new StreamSelectLoop();
        $adapter = new OWebsocketKeepAliveLoop($loop);
        $owned = 0;
        $external = 0;
        $adapter->addPeriodicTimer(0.001, static function () use (&$owned): void { $owned++; });
        $adapter->addTimer(0.001, static function () use (&$owned): void { $owned++; });
        $loop->addTimer(0.002, static function () use (&$external): void { $external++; });
        $adapter->cancelAll();
        $adapter->cancelAll();
        $loop->addTimer(0.02, static function () use ($loop): void { $loop->stop(); });
        $loop->run();
        self::assertSame(0, $owned);
        self::assertSame(1, $external);
    }
}
