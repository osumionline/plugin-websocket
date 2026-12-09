<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Web\ORequest;

/** Test-only protected action restricted to a fixed synthetic room. */
final class ChannelProbeComponent {
    /**
     * Exercise membership operations on the caller and return aggregate counts.
     * @param ORequest $request Incoming request.
     * @return string JSON test snapshot.
     */
    public function render(ORequest $request): string {
        $operation = $request->getParamString('operation', 'status');
        $changed = match ($operation) {
            'join' => OWebsocket::joinChannel('room:12'),
            'leave' => OWebsocket::leaveChannel('room:12'),
            default => false,
        };
        return json_encode([
            'changed' => $changed,
            'joined' => in_array('room:12', OWebsocket::getConnectionChannels(), true),
            'members' => count(OWebsocket::getChannelConnections('room:12')),
        ], JSON_THROW_ON_ERROR);
    }
}
