<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures;

use LogicException;
use React\EventLoop\LoopInterface;
use React\EventLoop\Timer\Timer;
use React\EventLoop\TimerInterface;

/** Deterministic clock for heartbeat unit tests; real sockets use ReactPHP. */
final class HeartbeatLoop implements LoopInterface {
    private float $now = 0.0;
    /** @var array<int, array{timer: TimerInterface, due: float}> */
    private array $timers = [];

    /**
     * Schedule a one-shot callback on the virtual clock.
     * @param float $interval Seconds.
     * @param callable $callback Callback.
     * @return TimerInterface Timer handle.
     */
    public function addTimer($interval, $callback): TimerInterface {
        $timer = new Timer($interval, $callback);
        $this->timers[spl_object_id($timer)] = ['timer' => $timer, 'due' => $this->now + $interval];
        return $timer;
    }

    /**
     * Remove a timer.
     * @param TimerInterface $timer Timer handle.
     * @return void
     */
    public function cancelTimer(TimerInterface $timer): void {
        unset($this->timers[spl_object_id($timer)]);
    }

    /**
     * Advance simulated time and run all due callbacks in deadline order.
     * @param float $seconds Time to advance.
     * @return void
     */
    public function advance(float $seconds): void {
        $until = $this->now + $seconds;
        $guard = 0;
        while ($this->timers !== []) {
            uasort($this->timers, static fn (array $a, array $b): int => $a['due'] <=> $b['due']);
            $next = reset($this->timers);
            if ($next['due'] > $until) {
                break;
            }
            if (++$guard > 1000) {
                throw new LogicException('Heartbeat test timer runaway.');
            }
            $this->now = $next['due'];
            $timer = $next['timer'];
            $this->cancelTimer($timer);
            ($timer->getCallback())($timer);
        }
        $this->now = $until;
    }

    /**
     * Return the currently scheduled timers for ownership and stale-callback assertions.
     * @return list<TimerInterface> Pending timer handles.
     */
    public function pending(): array {
        return array_values(array_column($this->timers, 'timer'));
    }

    /**
     * Reject periodic timers; heartbeat uses one-shot timers only.
     * @param float $interval Seconds.
     * @param callable $callback Callback.
     * @return never
     */
    public function addPeriodicTimer($interval, $callback): never { throw new LogicException('Unexpected periodic timer.'); }

    /**
     * No streams are used by this clock.
     * @param resource $stream Stream.
     * @param callable $listener Callback.
     * @return never
     */
    public function addReadStream($stream, $listener): never { throw new LogicException('Unexpected read stream.'); }

    /**
     * No streams are used by this clock.
     * @param resource $stream Stream.
     * @param callable $listener Callback.
     * @return never
     */
    public function addWriteStream($stream, $listener): never { throw new LogicException('Unexpected write stream.'); }

    /**
     * No streams are used by this clock.
     * @param resource $stream Stream.
     * @return never
     */
    public function removeReadStream($stream): never { throw new LogicException('Unexpected read stream.'); }

    /**
     * No streams are used by this clock.
     * @param resource $stream Stream.
     * @return never
     */
    public function removeWriteStream($stream): never { throw new LogicException('Unexpected write stream.'); }

    /**
     * Future ticks are outside this fixture's contract.
     * @param callable $listener Callback.
     * @return never
     */
    public function futureTick($listener): never { throw new LogicException('Unexpected future tick.'); }

    /**
     * Signals are outside this fixture's contract.
     * @param int $signal Signal number.
     * @param callable $listener Callback.
     * @return never
     */
    public function addSignal($signal, $listener): never { throw new LogicException('Unexpected signal.'); }

    /**
     * Signals are outside this fixture's contract.
     * @param int $signal Signal number.
     * @param callable $listener Callback.
     * @return never
     */
    public function removeSignal($signal, $listener): never { throw new LogicException('Unexpected signal.'); }

    /**
     * Use advance() instead of running a real loop.
     * @return never
     */
    public function run(): never { throw new LogicException('Use advance().'); }

    /**
     * Use advance() instead of running a real loop.
     * @return never
     */
    public function stop(): never { throw new LogicException('Use advance().'); }
}
