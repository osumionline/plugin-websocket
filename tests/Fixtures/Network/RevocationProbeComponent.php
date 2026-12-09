<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Web\ORequest;

/** Test-only administrative probe with fixed synthetic targets, not a production action. */
final class RevocationProbeComponent {
    /**
     * Request local revocation of a fixture session or its owning user.
     * Only the separate fixture administrator identity may invoke it.
     * @param ORequest $request Incoming request.
     * @return string JSON count of removed registrations.
     */
    public function render(ORequest $request): string {
        if ((OWebsocket::getUserData()['id'] ?? null) !== 8) {
            return '{"status":"error","error":"unauthorized"}';
        }
        $count = match ($request->getParamString('scope', '')) {
            'session' => OWebsocket::revokeSession(7, 'fixture-a'),
            'user' => OWebsocket::revokeUser(7),
            default => 0,
        };
        return json_encode(['revoked' => $count], JSON_THROW_ON_ERROR);
    }
}
