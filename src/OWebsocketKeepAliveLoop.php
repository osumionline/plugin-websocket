<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;

/** @internal Retain Ratchet's keepalive timer without a second event loop. */
final class OWebsocketKeepAliveLoop implements LoopInterface {
    /** @var array<int, TimerInterface> */
    private array $timers = [];

    /**
     * Wrap the existing server loop; used only by Ratchet enableKeepAlive().
     * @param LoopInterface $loop Shared event loop.
     * @return void
     */
    public function __construct(private readonly LoopInterface $loop) {}

    /**
     * Cancel the timers registered through this adapter, not external timers.
     * @return void
     */
    public function cancelAll(): void {
        foreach ($this->timers as $timer) {
            $this->loop->cancelTimer($timer);
        }
        $this->timers = [];
    }

    /**
     * Register a readable stream on the shared loop.
     * @param resource $stream Stream.
     * @param callable $listener Read callback.
     * @return void
     */
    public function addReadStream($stream, $listener): void {
        $this->loop->addReadStream($stream, $listener);
    }

    /**
     * Register a writable stream on the shared loop.
     * @param resource $stream Stream.
     * @param callable $listener Write callback.
     * @return void
     */
    public function addWriteStream($stream, $listener): void {
        $this->loop->addWriteStream($stream, $listener);
    }

    /**
     * Remove a read listener.
     * @param resource $stream Stream.
     * @return void
     */
    public function removeReadStream($stream): void {
        $this->loop->removeReadStream($stream);
    }

    /**
     * Remove a write listener.
     * @param resource $stream Stream.
     * @return void
     */
    public function removeWriteStream($stream): void {
        $this->loop->removeWriteStream($stream);
    }

    /**
     * Schedule and track a one-shot timer.
     * @param float $interval Seconds.
     * @param callable $callback Timer callback.
     * @return TimerInterface Scheduled timer.
     */
    public function addTimer($interval, $callback): TimerInterface {
        $timer = $this->loop->addTimer($interval, function (TimerInterface $timer) use ($callback): void {
            unset($this->timers[spl_object_id($timer)]);
            $callback($timer);
        });
        $this->timers[spl_object_id($timer)] = $timer;
        return $timer;
    }

    /**
     * Schedule and retain the periodic keepalive timer handle.
     * @param float $interval Seconds.
     * @param callable $callback Timer callback.
     * @return TimerInterface Scheduled timer.
     */
    public function addPeriodicTimer($interval, $callback): TimerInterface {
        $timer = $this->loop->addPeriodicTimer($interval, $callback);
        $this->timers[spl_object_id($timer)] = $timer;
        return $timer;
    }

    /**
     * Cancel a timer and release its handle.
     * @param TimerInterface $timer Timer handle.
     * @return void
     */
    public function cancelTimer(TimerInterface $timer): void {
        unset($this->timers[spl_object_id($timer)]);
        $this->loop->cancelTimer($timer);
    }

    /**
     * Forward a future tick.
     * @param callable $listener Callback.
     * @return void
     */
    public function futureTick($listener): void {
        $this->loop->futureTick($listener);
    }

    /**
     * Forward signal registration.
     * @param int $signal Signal number.
     * @param callable $listener Callback.
     * @return void
     */
    public function addSignal($signal, $listener): void {
        $this->loop->addSignal($signal, $listener);
    }

    /**
     * Forward signal removal.
     * @param int $signal Signal number.
     * @param callable $listener Callback.
     * @return void
     */
    public function removeSignal($signal, $listener): void {
        $this->loop->removeSignal($signal, $listener);
    }

    /**
     * Run the shared loop, not an independent loop.
     * @return void
     */
    public function run(): void {
        $this->loop->run();
    }

    /**
     * Stop the shared loop.
     * @return void
     */
    public function stop(): void {
        $this->loop->stop();
    }
}
