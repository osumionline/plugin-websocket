<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Web\ORequest;

/** Test-only action exposing only a connection count. */
final class ConnectionCountComponent {
    /**
     * Return the number of registered connections, without exposing credentials.
     * @param ORequest $request Incoming request.
     * @return string JSON connection count.
     */
    public function render(ORequest $request): string {
        $info = json_decode(OWebsocket::getDebugInfo(), true, 512, JSON_THROW_ON_ERROR);
        return json_encode(['connections' => count($info['connections'])], JSON_THROW_ON_ERROR);
    }
}
