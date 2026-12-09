<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use Closure;
use InvalidArgumentException;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use LogicException;
use Throwable;

/**
 * Registry for application-owned timers on the WebSocket server loop.
 * @internal Use the public OWebsocket facade to register or cancel timers.
 */
final class OWebsocketTimerRegistry {
    private ?LoopInterface $loop = null;
    private int $next_id = 1;

    /** @var array<int, array{interval: float, periodic: bool, callback: Closure, timer: ?TimerInterface}> */
    private array $timers = [];

    /**
     * Register a timer, deferring its scheduling until a loop is attached.
     *
     * @param float $interval Interval in seconds, finite and strictly positive.
     * @param callable(): void $callback Synchronous application callback.
     * @param bool $periodic Whether to repeat the timer.
     * @throws InvalidArgumentException If the interval is invalid.
     * @return int Unique timer identifier within this registry.
     */
    public function add(float $interval, callable $callback, bool $periodic): int {
        if (!is_finite($interval) || $interval <= 0.0) {
            throw new InvalidArgumentException('WebSocket timer interval must be finite and greater than zero.');
        }
        $id = $this->next_id++;
        $this->timers[$id] = [
            'interval' => $interval,
            'periodic' => $periodic,
            'callback' => Closure::fromCallable($callback),
            'timer' => null
        ];
        if ($this->loop !== null) {
            try {
                $this->schedule($id);
            } catch (Throwable $e) {
                unset($this->timers[$id]);
                throw $e;
            }
        }
        return $id;
    }

    /**
     * Check whether a timer is pending or scheduled.
     *
     * @param int $id Timer identifier.
     * @return bool Whether the timer is still registered.
     */
    public function has(int $id): bool {
        return isset($this->timers[$id]);
    }

    /**
     * Cancel a pending or scheduled timer. Repeated cancellation is harmless.
     *
     * @param int $id Timer identifier.
     * @return bool Whether a timer was found and cancelled.
     */
    public function cancel(int $id): bool {
        if (!$this->has($id)) {
            return false;
        }
        $timer = $this->timers[$id]['timer'];
        unset($this->timers[$id]);
        if ($timer !== null && $this->loop !== null) {
            $this->loop->cancelTimer($timer);
        }
        return true;
    }

    /**
     * Determine whether a server loop is already attached.
     *
     * @return bool Whether the registry is active.
     */
    public function isActive(): bool {
        return $this->loop !== null;
    }

    /**
     * Schedule all pending timers on the same loop that will run Ratchet.
     *
     * @param LoopInterface $loop Server event loop.
     * @throws LogicException If a loop is already attached.
     * @return void
     */
    public function attachLoop(LoopInterface $loop): void {
        if ($this->isActive()) {
            throw new LogicException('WebSocket timer registry already has an active loop.');
        }
        $this->loop = $loop;
        try {
            foreach (array_keys($this->timers) as $id) {
                $this->schedule($id);
            }
        } catch (Throwable $e) {
            $this->detachLoop();
            throw $e;
        }
    }

    /**
     * Cancel all application timers and release the loop reference.
     * Identifiers are never reset, so old handles cannot cancel new timers.
     *
     * @return void
     */
    public function detachLoop(): void {
        foreach (array_keys($this->timers) as $id) {
            $this->cancel($id);
        }
        $this->loop = null;
    }

    /**
     * Schedule one registered timer on the attached loop.
     *
     * @param int $id Timer identifier.
     * @return void
     */
    private function schedule(int $id): void {
        $entry = $this->timers[$id];
        $callback = function () use ($id): void {
            $this->execute($id);
        };
        $this->timers[$id]['timer'] = $entry['periodic']
            ? $this->loop->addPeriodicTimer($entry['interval'], $callback)
            : $this->loop->addTimer($entry['interval'], $callback);
    }

    /**
     * Execute a registered callback, removing one-shot timers before invocation.
     * Failures do not stop the loop or implicitly cancel periodic timers.
     *
     * @param int $id Timer identifier.
     * @return void
     */
    private function execute(int $id): void {
        if (!$this->has($id)) {
            return;
        }
        $entry = $this->timers[$id];
        if (!$entry['periodic']) {
            unset($this->timers[$id]);
        }
        try {
            ($entry['callback'])();
        } catch (Throwable $e) {
            // Do not expose exception messages, callback data or stack traces.
            // Reporting is independent of debug mode; even a logging failure
            // must not turn a recoverable application error into a loop error.
            try {
                error_log(sprintf('[OWebsocket] Timer %d callback failed.', $id));
            } catch (Throwable $logging_error) {
                // No safe secondary reporting channel is guaranteed here.
            }
        }
    }
}
