<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketLifecycleNotification;
use Osumi\OsumiFramework\Web\ORequest;

/** Test-only observer exposing lifecycle snapshots from the child process. */
final class LifecycleProbeComponent {
    /** @var list<array<string,mixed>> */
    public static array $events = [];
    public static int $calls = 0;

    /**
     * Record a credential-free notification and the implicit callback context.
     * @param OWebsocketLifecycleNotification $notification Lifecycle snapshot.
     * @return void
     */
    public static function observe(OWebsocketLifecycleNotification $notification): void {
        self::$events[] = [
            'event' => $notification->event->value,
            'connectionId' => $notification->connection_id,
            'userId' => $notification->user_id,
            'count' => $notification->user_connection_count,
            'reason' => $notification->reason,
            'context' => OWebsocket::getCurrentConnectionId(),
        ];
    }

    /**
     * Return snapshots for test assertions, not a production endpoint.
     * @param ORequest $request Incoming request.
     * @return string JSON snapshot list.
     */
    public function render(ORequest $request): string {
        self::$calls++;
        return json_encode(['events' => self::$events], JSON_THROW_ON_ERROR);
    }
}
