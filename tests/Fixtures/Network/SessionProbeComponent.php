<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Web\ORequest;

/** Test-only action returning a non-secret marker from validated session metadata. */
final class SessionProbeComponent {
    /**
     * Return the session's synthetic label and user identifier, never its token.
     * @param ORequest $request Incoming request.
     * @return string JSON session marker.
     */
    public function render(ORequest $request): string {
        $data = OWebsocket::getUserData();
        return json_encode(['id' => $data['id'] ?? null, 'session' => $data['session'] ?? null], JSON_THROW_ON_ERROR);
    }
}
