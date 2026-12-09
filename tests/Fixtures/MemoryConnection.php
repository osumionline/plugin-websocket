<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures;

use Closure;
use Ratchet\ConnectionInterface;

/** In-memory connection double; no socket or protocol simulation. */
final class MemoryConnection implements ConnectionInterface {
    /** @var list<string> */
    public array $messages = [];

    public int $closeCalls = 0;

    /** @var (Closure(): void)|null Optional synchronous transport callback. */
    public ?Closure $onClose = null;

    /** @var (Closure(): void)|null Optional callback before capturing a send. */
    public ?Closure $onSend = null;

    /**
     * Create a connection with a stable resource identifier.
     *
     * @param int|string $resourceId Connection identifier.
     */
    public function __construct(public int|string $resourceId) {}

    /**
     * Capture a message sent to this connection.
     *
     * @param mixed $data Outgoing message.
     * @return ConnectionInterface This connection.
     */
    public function send($data): ConnectionInterface {
        if ($this->onSend !== null) {
            ($this->onSend)();
        }
        $this->messages[] = (string) $data;
        return $this;
    }

    /**
     * Record a close request and optionally trigger a synchronous callback.
     *
     * @return void
     */
    public function close(): void {
        $this->closeCalls++;
        if ($this->onClose !== null) {
            ($this->onClose)();
        }
    }
}
