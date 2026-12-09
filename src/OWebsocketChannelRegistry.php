<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use InvalidArgumentException;
use Ratchet\ConnectionInterface;

/** Internal, process-local channel membership index. No authorization or delivery. */
final class OWebsocketChannelRegistry {
    /** @var array<string, array<int, ConnectionInterface>> Channel to exact socket objects. */
    private array $channels = [];

    /** @var array<int, array<string, object>> Socket object identity to membership stamps. */
    private array $memberships = [];

    private int $membership_count = 0;

    /**
     * Validate a case-sensitive channel name without normalizing it.
     * @param string $channel Channel name.
     * @throws InvalidArgumentException If the name is not a supported identifier.
     * @return void
     */
    public static function validateName(string $channel): void {
        if (preg_match('/\A[A-Za-z][A-Za-z0-9._:-]{0,127}\z/', $channel) !== 1) {
            throw new InvalidArgumentException('Invalid WebSocket channel name.');
        }
    }

    /**
     * Add an exact socket to a channel, creating it on demand.
     * @param string $channel Validated channel name.
     * @param ConnectionInterface $socket Registered socket.
     * @return bool Whether a new membership was created.
     */
    public function join(string $channel, ConnectionInterface $socket): bool {
        self::validateName($channel);
        $key = spl_object_id($socket);
        if (isset($this->channels[$channel][$key])) {
            return false;
        }
        $this->channels[$channel][$key] = $socket;
        $this->memberships[$key][$channel] = new \stdClass();
        $this->membership_count++;
        return true;
    }

    /**
     * Remove an exact socket from a channel and prune empty indexes.
     * @param string $channel Channel name.
     * @param ConnectionInterface $socket Registered or departing socket.
     * @return bool Whether a membership was removed.
     */
    public function leave(string $channel, ConnectionInterface $socket): bool {
        self::validateName($channel);
        $key = spl_object_id($socket);
        if (($this->channels[$channel][$key] ?? null) !== $socket) {
            return false;
        }
        unset($this->channels[$channel][$key], $this->memberships[$key][$channel]);
        if ($this->channels[$channel] === []) {
            unset($this->channels[$channel]);
        }
        if ($this->memberships[$key] === []) {
            unset($this->memberships[$key]);
        }
        $this->membership_count--;
        return true;
    }

    /**
     * Remove all memberships of the exact socket, without scanning other channels.
     * @param ConnectionInterface $socket Departing or reassigned socket.
     * @return int Number of removed memberships.
     */
    public function removeAll(ConnectionInterface $socket): int {
        $count = 0;
        foreach ($this->channelsFor($socket) as $channel) {
            if ($this->leave($channel, $socket)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Return a snapshot of exact socket objects in insertion order.
     * @param string $channel Channel name.
     * @return list<ConnectionInterface> Current members, empty if absent.
     */
    public function members(string $channel): array {
        self::validateName($channel);
        return array_values($this->channels[$channel] ?? []);
    }

    /**
     * Capture the exact lifetime of a membership, including leave/rejoin cycles.
     * @param string $channel Validated channel name.
     * @param ConnectionInterface $socket Exact socket.
     * @return object|null Membership stamp, or null when absent.
     */
    public function membershipStamp(string $channel, ConnectionInterface $socket): ?object {
        $key = spl_object_id($socket);
        if (($this->channels[$channel][$key] ?? null) !== $socket) {
            return null;
        }
        return $this->memberships[$key][$channel];
    }

    /**
     * List memberships of one socket in insertion order.
     * @param ConnectionInterface $socket Registered socket.
     * @return list<string> Channel names.
     */
    public function channelsFor(ConnectionInterface $socket): array {
        return array_keys($this->memberships[spl_object_id($socket)] ?? []);
    }

    /**
     * Count nonempty channels and total memberships without exposing names.
     * @return array{channels:int,channel_memberships:int} Aggregate counts.
     */
    public function counts(): array {
        return ['channels' => count($this->channels), 'channel_memberships' => $this->membership_count];
    }
}
