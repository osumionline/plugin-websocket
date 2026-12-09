<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use InvalidArgumentException;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketTimerRegistry;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use React\EventLoop\StreamSelectLoop;
use ReflectionProperty;
use RuntimeException;

/** Optional external sources use the existing application timer lifecycle. */
final class OWebsocketEventSourceTest extends WebsocketTestCase {
    /**
     * Obtain the application's timer registry.
     * @return OWebsocketTimerRegistry Timer registry.
     */
    private function registry(): OWebsocketTimerRegistry {
        return (new ReflectionProperty(OWebsocket::class, 'timer_registry'))->getValue();
    }

    /**
     * Run pending callbacks on an isolated loop with a watchdog.
     * @return void
     */
    private function runSource(): void {
        $loop = new StreamSelectLoop();
        $this->registry()->attachLoop($loop);
        $timed_out = false;
        $guard = $loop->addTimer(2.0, static function () use ($loop, &$timed_out): void {
            $timed_out = true;
            $loop->stop();
        });
        try {
            // Source tests cancel their timers before the guard fires. Stop once
            // no owned timers remain, using an independent short periodic observer.
            $observer = $loop->addPeriodicTimer(0.01, function () use ($loop): void {
                if ($this->registry()->count() === 0) {
                    $loop->stop();
                }
            });
            try {
                $loop->run();
            } finally {
                $loop->cancelTimer($observer);
            }
        } finally {
            $loop->cancelTimer($guard);
            $this->registry()->detachLoop();
        }
        self::assertFalse($timed_out);
    }

    /**
     * Registration is lazy and cancellation does not call either callback.
     * @return void
     */
    public function testPendingSourceCanBeCancelled(): void {
        $calls = 0;
        $id = OWebsocket::addEventSource(300, static function (int $limit) use (&$calls): array {
            $calls++;
            return [];
        }, static function (mixed $event) use (&$calls): void { $calls++; });
        self::assertFalse($this->registry()->isActive());
        self::assertSame(1, OWebsocket::getDiagnostics()['timers']);
        self::assertTrue(OWebsocket::cancelTimer($id));
        self::assertFalse(OWebsocket::hasTimer($id));
        self::assertSame(0, $calls);
    }

    /**
     * Every callback gets its own context and events are processed in list order.
     * @return void
     */
    public function testOrderedBatchesAndIsolatedCallbacks(): void {
        $this->connect(1);
        $this->connect(2);
        $seen = [];
        $contexts = [];
        $polls = 0;
        $id = 0;
        $id = OWebsocket::addEventSource(0.005, static function (int $limit) use (&$polls, &$contexts, &$seen): array {
            $contexts[] = OWebsocket::getCurrentConnectionId();
            $seen[] = $limit;
            OWebsocket::setCurrentConnectionId(1);
            return ++$polls === 1 ? [] : ['first', 'second'];
        }, static function (mixed $event) use (&$seen, &$contexts, &$id): void {
            $contexts[] = OWebsocket::getCurrentConnectionId();
            $seen[] = $event;
            OWebsocket::setCurrentConnectionId(1);
            if ($event === 'second') OWebsocket::cancelTimer($id);
        }, 2);
        $this->runSource();
        self::assertSame([2, 2, 'first', 'second'], $seen);
        self::assertSame([null, null, null, null], $contexts);
        self::assertSame(2, OWebsocket::getCurrentConnectionId());
    }

    /**
     * Oversized, associative and non-array batches are rejected as a whole.
     * @return void
     */
    public function testInvalidBatchesDoNotDispatchPartialEvents(): void {
        $polls = 0;
        $seen = [];
        $id = 0;
        $id = OWebsocket::addEventSource(0.005, static function (int $limit) use (&$polls): mixed {
            return match (++$polls) { 1 => [1, 2, 3], 2 => ['key' => 'private'], 3 => 'private', default => [4] };
        }, static function (mixed $event) use (&$seen, &$id): void {
            $seen[] = $event;
            OWebsocket::cancelTimer($id);
        }, 2);
        $this->runSource();
        self::assertSame([4], $seen);
        self::assertSame(array_fill(0, 3, 'event_source_invalid_batch'), array_column($this->logs, 'event'));
        self::assertStringNotContainsString('private', json_encode($this->logs));
    }

    /**
     * Poll and handler failures leave the source registered for its next tick.
     * @return void
     */
    public function testFailuresAbortOnlyCurrentBatch(): void {
        $polls = 0;
        $seen = [];
        $id = 0;
        $id = OWebsocket::addEventSource(0.005, static function (int $limit) use (&$polls): array {
            return match (++$polls) { 1 => throw new RuntimeException('private'), 2 => ['fail', 'skip'], default => ['retry'] };
        }, static function (mixed $event) use (&$seen, &$id): void {
            $seen[] = $event;
            if ($event === 'fail') throw new RuntimeException('private');
            OWebsocket::cancelTimer($id);
        });
        $this->runSource();
        self::assertSame(['fail', 'retry'], $seen);
        self::assertSame(['event_source_poll_failed', 'event_source_handler_failed'], array_column($this->logs, 'event'));
        self::assertStringNotContainsString('private', json_encode($this->logs));
    }

    /**
     * A source cancelled during its read cannot dispatch the returned events.
     * @return void
     */
    public function testCancellationDuringPollPreventsConsumption(): void {
        $seen = [];
        $id = 0;
        $id = OWebsocket::addEventSource(0.005, static function (int $limit) use (&$id): array {
            OWebsocket::cancelTimer($id);
            return [1, 2];
        }, static function (mixed $event) use (&$seen): void { $seen[] = $event; });
        $this->runSource();
        self::assertSame([], $seen);
    }

    /**
     * Cancellation from a handler prevents the rest of the batch from running.
     * @return void
     */
    public function testCancellationDuringHandlingStopsBatch(): void {
        $seen = [];
        $id = 0;
        $id = OWebsocket::addEventSource(0.005, static fn (int $limit): array => [1, 2],
            static function (mixed $event) use (&$seen, &$id): void {
                $seen[] = $event;
                OWebsocket::cancelTimer($id);
            });
        $this->runSource();
        self::assertSame([1], $seen);
    }

    /**
     * Detaching the server's timer registry cancels sources but not external timers.
     * @return void
     */
    public function testDetachClearsSourcesWithoutCancellingExternalTimers(): void {
        $polls = 0;
        $external = 0;
        $old = OWebsocket::addEventSource(0.005, static function (int $limit) use (&$polls): array {
            $polls++;
            return [];
        }, static function (mixed $event): void {});
        $loop = new StreamSelectLoop();
        $this->registry()->attachLoop($loop);
        $loop->addTimer(0.01, static function () use ($loop, &$external): void {
            $external++;
            $loop->stop();
        });
        $this->registry()->detachLoop();
        $loop->run();
        self::assertSame(0, $polls);
        self::assertSame(1, $external);
        self::assertFalse(OWebsocket::hasTimer($old));
        $new = 0;
        $new = OWebsocket::addEventSource(0.005, static function (int $limit) use (&$new): array {
            OWebsocket::cancelTimer($new);
            return [];
        }, static function (mixed $event): void {});
        self::assertFalse(OWebsocket::cancelTimer($old));
        self::assertTrue(OWebsocket::hasTimer($new));
        $this->runSource();
        self::assertSame(0, $polls);
    }

    /**
     * Invalid registration cannot leave a timer behind.
     * @return void
     */
    public function testInvalidRegistration(): void {
        foreach ([[0.0, 1], [INF, 1], [1.0, 0], [1.0, -1]] as [$interval, $limit]) {
            try {
                OWebsocket::addEventSource($interval, static fn (int $max): array => [], static function (mixed $event): void {}, $limit);
                self::fail('Invalid source accepted.');
            } catch (InvalidArgumentException) {
                self::assertSame(0, OWebsocket::getDiagnostics()['timers']);
            }
        }
    }
}
