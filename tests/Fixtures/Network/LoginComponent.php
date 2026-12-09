<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Web\ORequest;

/** Test-only login action using synthetic credentials. */
final class LoginComponent {
    /**
     * Validate and associate the current connection.
     * @param ORequest $request Incoming request.
     * @return string JSON login result.
     */
    public function render(ORequest $request): string {
        $token = $request->getParamString('token', '') ?? '';
        $user = OWebsocket::validateToken($token);
        if ($user === null) {
            return '{"status":"error","error":"unauthorized"}';
        }
        OWebsocket::setUserData($user['id'], $token);
        return '{"status":"ok"}';
    }
}
