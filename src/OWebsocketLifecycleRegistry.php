<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use Closure;
use SplQueue;
use Throwable;

/** @internal Synchronous, ordered lifecycle notification dispatcher. */
final class OWebsocketLifecycleRegistry {
    private int $next_id = 1;
    /** @var array<int, array{event: OWebsocketLifecycleEvent, callback: Closure}> */
    private array $listeners = [];
    /** @var SplQueue<OWebsocketLifecycleNotification> */
    private SplQueue $queue;
    private bool $dispatching = false;

    /**
     * Initialize the notification queue.
     * @return void
     */
    public function __construct() {
        $this->queue = new SplQueue();
    }

    /**
     * Register a listener in insertion order.
     * @param OWebsocketLifecycleEvent $event Transition of interest.
     * @param callable(OWebsocketLifecycleNotification): void $listener Synchronous callback.
     * @return int Process-local listener identifier.
     */
    public function add(OWebsocketLifecycleEvent $event, callable $listener): int {
        $id = $this->next_id++;
        $this->listeners[$id] = ['event' => $event, 'callback' => Closure::fromCallable($listener)];
        return $id;
    }

    /**
     * Remove a registered listener, including one not yet invoked for the current event.
     * @param int $id Listener identifier.
     * @return bool Whether a listener was removed.
     */
    public function remove(int $id): bool {
        if (!isset($this->listeners[$id])) {
            return false;
        }
        unset($this->listeners[$id]);
        return true;
    }

    /**
     * Queue a committed batch. Reentrant transitions append after the existing batch.
     * New listeners become eligible on the next notification; removed listeners are skipped.
     * @param list<OWebsocketLifecycleNotification> $events Ordered snapshots.
     * @return void
     */
    public function emit(array $events): void {
        foreach ($events as $event) {
            $this->queue->enqueue($event);
        }
        if ($this->dispatching) {
            return;
        }
        $this->dispatching = true;
        try {
            while (!$this->queue->isEmpty()) {
                $event = $this->queue->dequeue();
                foreach (array_keys($this->listeners) as $id) {
                    $listener = $this->listeners[$id] ?? null;
                    if ($listener === null || $listener['event'] !== $event->event) {
                        continue;
                    }
                    try {
                        ($listener['callback'])($event);
                    } catch (Throwable $e) {
                        $this->reportFailure($id, $event->event);
                    }
                }
            }
        } finally {
            $this->dispatching = false;
        }
    }

    /**
     * Report a listener failure without disclosing exception contents or event data.
     * @param int $id Listener identifier.
     * @param OWebsocketLifecycleEvent $event Event type.
     * @return void
     */
    private function reportFailure(int $id, OWebsocketLifecycleEvent $event): void {
        try {
            error_log(sprintf('[OWebsocket] Lifecycle listener %d for %s failed.', $id, $event->value));
        } catch (Throwable $logging_error) {
            // Logging must not interrupt delivery or transport cleanup.
        }
    }
}
