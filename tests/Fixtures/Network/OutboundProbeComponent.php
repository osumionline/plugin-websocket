<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Web\ORequest;

/** Test-only push probe with a synthetic credential expiry switch. */
final class OutboundProbeComponent {
    public static bool $expired = false;

    /**
     * Invalidate one synthetic credential and schedule a sequence of pushes.
     * @param ORequest $request Incoming request.
     * @return string JSON acknowledgement.
     */
    public function render(ORequest $request): string {
        if ((OWebsocket::getUserData()['id'] ?? null) !== 8) {
            return '{"status":"error","error":"unauthorized"}';
        }
        self::$expired = true;
        OWebsocket::addTimer(0.01, static function (): void {
            OWebsocket::sendToUser(7, '{"event":"directed"}');
            OWebsocket::broadcastAuthenticated('{"event":"protected"}');
            // Ordered public marker proves no protected frames preceded it on denied peers.
            OWebsocket::broadcast('{"event":"public"}');
        });
        return '{"status":"ok"}';
    }
}
