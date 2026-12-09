<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use InvalidArgumentException;
use LogicException;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketTimerRegistry;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\MemoryConnection;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use React\EventLoop\StreamSelectLoop;
use ReflectionProperty;
use RuntimeException;

/** Timer API regression tests using a real, independent ReactPHP loop. */
final class OWebsocketTimerTest extends WebsocketTestCase {
    /**
     * Obtain the registry without creating a global event loop.
     * @return OWebsocketTimerRegistry Registry used by the public facade.
     */
    private function registry(): OWebsocketTimerRegistry {
        return (new ReflectionProperty(OWebsocket::class, 'timer_registry'))->getValue();
    }

    /**
     * Activate pending timers on an isolated ReactPHP loop.
     * @return StreamSelectLoop Attached event loop.
     */
    private function attach(): StreamSelectLoop {
        $loop = new StreamSelectLoop();
        $this->registry()->attachLoop($loop);
        return $loop;
    }

    /**
     * Run a loop with a watchdog so regressions cannot hang the suite.
     * @param StreamSelectLoop $loop Loop to run.
     * @return void
     */
    private function runBounded(StreamSelectLoop $loop): void {
        $timed_out = false;
        $watchdog = $loop->addTimer(2.0, static function () use ($loop, &$timed_out): void {
            $timed_out = true;
            $loop->stop();
        });
        try {
            $loop->run();
        } finally {
            $loop->cancelTimer($watchdog);
        }
        self::assertFalse($timed_out, 'Timer test reached its watchdog.');
    }

    /**
     * A pending timer does not require an event loop and can be cancelled.
     * @return void
     */
    public function testPendingTimerCanBeCancelled(): void {
        $calls = 0;
        $id = OWebsocket::addPeriodicTimer(0.001, static function () use (&$calls): void { $calls++; });
        self::assertFalse($this->registry()->isActive());
        self::assertSame(0, $calls);
        self::assertTrue(OWebsocket::hasTimer($id));
        self::assertTrue(OWebsocket::cancelTimer($id));
        self::assertFalse(OWebsocket::hasTimer($id));
        self::assertFalse(OWebsocket::cancelTimer($id));
        $loop = $this->attach();
        $loop->addTimer(0.01, static function () use ($loop): void { $loop->stop(); });
        $this->runBounded($loop);
        self::assertSame(0, $calls);
    }

    /**
     * A pending one-shot runs once and is absent while executing.
     * @return void
     */
    public function testOneShotRunsOnceAfterAttach(): void {
        $calls = 0;
        $exists = null;
        $id = 0;
        $loop = null;
        $id = OWebsocket::addTimer(0.001, static function () use (&$calls, &$exists, &$id, &$loop): void {
            $calls++;
            $exists = OWebsocket::hasTimer($id);
            $loop->stop();
        });
        self::assertSame(0, $calls);
        $loop = $this->attach();
        $this->runBounded($loop);
        self::assertSame(1, $calls);
        self::assertFalse($exists);
        self::assertFalse(OWebsocket::hasTimer($id));
        self::assertFalse(OWebsocket::cancelTimer($id));
    }

    /**
     * A periodic timer may cancel itself without a fourth invocation.
     * @return void
     */
    public function testPeriodicTimerCanCancelItself(): void {
        $calls = 0;
        $cancelled = false;
        $id = 0;
        $loop = null;
        $id = OWebsocket::addPeriodicTimer(0.001, static function () use (&$calls, &$cancelled, &$id, &$loop): void {
            $calls++;
            if ($calls === 3) {
                $cancelled = OWebsocket::cancelTimer($id);
                OWebsocket::addTimer(0.02, static function () use ($loop): void { $loop->stop(); });
            }
        });
        $loop = $this->attach();
        $this->runBounded($loop);
        self::assertSame(3, $calls);
        self::assertTrue($cancelled);
        self::assertFalse(OWebsocket::hasTimer($id));
    }

    /**
     * Cancellation also removes a timer already scheduled on a live loop.
     * @return void
     */
    public function testScheduledTimerCanBeCancelled(): void {
        $calls = 0;
        $id = OWebsocket::addTimer(0.001, static function () use (&$calls): void { $calls++; });
        $loop = $this->attach();
        self::assertTrue(OWebsocket::cancelTimer($id));
        OWebsocket::addTimer(0.01, static function () use ($loop): void { $loop->stop(); });
        $this->runBounded($loop);
        self::assertSame(0, $calls);
        self::assertFalse(OWebsocket::hasTimer($id));
    }

    /**
     * A callback can register another timer while the server loop is running.
     * @return void
     */
    public function testTimerCanRegisterAnotherTimer(): void {
        $order = [];
        $second = null;
        $loop = null;
        $first = OWebsocket::addTimer(0.001, static function () use (&$order, &$second, &$loop): void {
            $order[] = 'first';
            $second = OWebsocket::addTimer(0.001, static function () use (&$order, $loop): void {
                $order[] = 'second';
                $loop->stop();
            });
        });
        $loop = $this->attach();
        $this->runBounded($loop);
        self::assertSame(['first', 'second'], $order);
        self::assertIsInt($second);
        self::assertNotSame($first, $second);
        self::assertFalse(OWebsocket::hasTimer($second));
    }

    /**
     * Exceptions are reported without secrets and do not stop other timers.
     * Periodic timers continue after an exception.
     * @return void
     */
    public function testCallbackExceptionsAreIsolated(): void {
        OWebsocket::setLogger(null); // Exercise the real default sink in an isolated file.
        $log = tempnam(sys_get_temp_dir(), 'ws-timer-');
        self::assertIsString($log);
        $previous_log = ini_get('error_log');
        ini_set('error_log', $log);
        try {
            $once_calls = 0;
            $periodic_calls = 0;
            $periodic = 0;
            $loop = null;
            $once = OWebsocket::addTimer(0.001, static function () use (&$once_calls): void {
                $once_calls++;
                throw new RuntimeException('fixture-secret-once');
            });
            $periodic = OWebsocket::addPeriodicTimer(0.002, static function () use (&$periodic_calls, &$periodic, &$loop): void {
                $periodic_calls++;
                if ($periodic_calls === 1) {
                    throw new \Error('fixture-secret-periodic');
                }
                OWebsocket::cancelTimer($periodic);
                OWebsocket::addTimer(0.01, static function () use ($loop): void { $loop->stop(); });
            });
            $loop = $this->attach();
            $this->runBounded($loop);
            self::assertSame(1, $once_calls);
            self::assertSame(2, $periodic_calls);
            self::assertFalse(OWebsocket::hasTimer($once));
            self::assertFalse(OWebsocket::hasTimer($periodic));
            $output = (string) file_get_contents($log);
            self::assertStringContainsString('Timer ' . $once . ' callback failed.', $output);
            self::assertStringContainsString('Timer ' . $periodic . ' callback failed.', $output);
            self::assertStringNotContainsString('fixture-secret', $output);
        } finally {
            ini_set('error_log', (string) $previous_log);
            unlink($log);
        }
    }

    /**
     * Timers never inherit a socket, and explicit user sends remain available.
     * @return void
     */
    public function testTimerRunsWithoutConnectionContext(): void {
        OWebsocket::setValidateMethod(static fn (string $token): ?array => $token === 'fixture-token' ? ['id' => 7] : null);
        $connection = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-token');
        $observations = [];
        $loop = null;
        OWebsocket::addTimer(0.001, static function () use (&$observations, &$loop): void {
            $observations = [OWebsocket::getCurrentConnectionId(), OWebsocket::getUserData()];
            OWebsocket::send('{"unexpected":true}');
            OWebsocket::sendToUser(7, '{"timer":true}');
            $loop->stop();
        });
        $loop = $this->attach();
        $this->runBounded($loop);
        self::assertSame([null, null], $observations);
        self::assertSame(['{"timer":true}'], $connection->messages);
        self::assertSame(1, OWebsocket::getCurrentConnectionId());
    }

    /**
     * A failed callback cannot restore an outer socket that has been replaced.
     * @return void
     */
    public function testTimerDoesNotRestoreReplacedContext(): void {
        $old = $this->connect(1);
        $replacement = new MemoryConnection(1);
        $loop = null;
        OWebsocket::addTimer(0.001, static function () use ($old, $replacement, &$loop): void {
            OWebsocket::removeConnectionObject($old);
            OWebsocket::addConnection($replacement);
            OWebsocket::setCurrentConnectionId(1);
            $loop->stop();
            throw new RuntimeException('fixture replacement');
        });
        $loop = $this->attach();
        $this->runBounded($loop);
        self::assertNull(OWebsocket::getCurrentConnectionId());
        OWebsocket::send('{}');
        self::assertSame([], $replacement->messages);
        OWebsocket::broadcast('{}');
        self::assertSame(['{}'], $replacement->messages);
    }

    /**
     * Detaching cancels pending callbacks and stale handles cannot target new ones.
     * @return void
     */
    public function testDetachCancelsTimersAndKeepsIdentifiersUnique(): void {
        $calls = 0;
        $old = OWebsocket::addPeriodicTimer(0.001, static function () use (&$calls): void { $calls++; });
        $loop = $this->attach();
        $this->registry()->detachLoop();
        self::assertFalse($this->registry()->isActive());
        self::assertFalse(OWebsocket::hasTimer($old));
        $new = OWebsocket::addTimer(0.001, static function () use (&$calls): void { $calls++; });
        self::assertNotSame($old, $new);
        self::assertFalse(OWebsocket::cancelTimer($old));
        self::assertTrue(OWebsocket::cancelTimer($new));
        $loop->addTimer(0.01, static function () use ($loop): void { $loop->stop(); });
        $this->runBounded($loop);
        self::assertSame(0, $calls);
    }

    /**
     * Only finite, strictly positive intervals are accepted.
     * @return void
     */
    public function testInvalidIntervalsAreRejected(): void {
        foreach ([0.0, -0.01, INF, -INF, NAN] as $interval) {
            foreach (['addTimer', 'addPeriodicTimer'] as $method) {
                try {
                    OWebsocket::$method($interval, static function (): void {});
                    self::fail('Invalid interval accepted by ' . $method);
                } catch (InvalidArgumentException $e) {
                    self::assertStringContainsString('finite and greater than zero', $e->getMessage());
                }
            }
        }
    }

    /**
     * Attaching another loop must not replace the active server loop.
     * @return void
     */
    public function testRejectsSecondLoop(): void {
        $id = OWebsocket::addTimer(1.0, static function (): void {});
        $this->attach();
        try {
            $this->registry()->attachLoop(new StreamSelectLoop());
            self::fail('A second loop was accepted.');
        } catch (LogicException $e) {
            self::assertTrue($this->registry()->isActive());
            self::assertTrue(OWebsocket::hasTimer($id));
        }
    }
}
