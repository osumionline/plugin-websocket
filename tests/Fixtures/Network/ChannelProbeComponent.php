<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Web\ORequest;

/** Test-only protected action restricted to a fixed synthetic room. */
final class ChannelProbeComponent {
    public static bool $denyAdmin = false;
    /**
     * Exercise membership operations on the caller and return aggregate counts.
     * @param ORequest $request Incoming request.
     * @return string JSON test snapshot.
     */
    public function render(ORequest $request): string {
        $operation = $request->getParamString('operation', 'status');
        if ($operation === 'push' || $operation === 'push-detailed') {
            if ((OWebsocket::getUserData()['id'] ?? null) !== 8) {
                return '{"status":"error","error":"unauthorized"}';
            }
            self::$denyAdmin = true;
            OutboundProbeComponent::$expired = true;
            OWebsocket::addTimer(0.01, static function () use ($operation): void {
                if ($operation === 'push-detailed') {
                    $result = OWebsocket::sendToChannelsDetailed(['room:12', 'room:25', 'room:12'], '{"event":"channel"}');
                    // Test fixture only: the production application should keep diagnostics private.
                    OWebsocket::broadcast(json_encode(['event' => 'marker', 'result' => $result], JSON_THROW_ON_ERROR));
                    return;
                }
                OWebsocket::sendToChannels(['room:12', 'room:25', 'room:12'], '{"event":"channel"}');
                // Public marker demonstrates that denied peers received no protected push.
                OWebsocket::broadcast('{"event":"marker"}');
            });
            return '{"status":"ok"}';
        }
        $changed = match ($operation) {
            'join' => OWebsocket::joinChannel('room:12'),
            'authorized-join' => OWebsocket::joinAuthorizedChannel('room:12'),
            'authorized-extra' => OWebsocket::joinAuthorizedChannel('room:25'),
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
