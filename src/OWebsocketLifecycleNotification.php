<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

/** Immutable snapshot of a committed lifecycle transition; contains no credentials. */
final readonly class OWebsocketLifecycleNotification {
    /**
     * Describe a transition without exposing socket objects, tokens or user metadata.
     *
     * @param OWebsocketLifecycleEvent $event Transition type.
     * @param int|string|null $connection_id Transport identifier, null for a user-wide event.
     * @param int|string|null $user_id Associated or former user, null for an anonymous socket.
     * @param int|null $user_connection_count Number of associations for the indicated user after this transition.
     * @param string $reason Stable reason code supplied by the plugin.
     * @return void
     */
    public function __construct(
        public OWebsocketLifecycleEvent $event,
        public int|string|null $connection_id,
        public int|string|null $user_id,
        public ?int $user_connection_count,
        public string $reason
    ) {}
}
