<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Web\ORequest;

/** Test-only action exposing aggregate diagnostics. */
final class ConnectionCountComponent {
    /**
     * Return the number of registered connections or aggregate diagnostics.
     * @param ORequest $request Incoming request.
     * @return string JSON connection count.
     */
    public function render(ORequest $request): string {
        $info = OWebsocket::getDiagnostics();
        return json_encode($request->getParam('diagnostics') === true ? $info : ['connections' => $info['connections']], JSON_THROW_ON_ERROR);
    }
}
