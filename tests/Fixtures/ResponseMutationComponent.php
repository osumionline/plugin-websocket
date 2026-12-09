<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures;

use Closure;
use Osumi\OsumiFramework\Web\ORequest;

/** Test-only component that changes state before producing a protected reply. */
final class ResponseMutationComponent {
    /** @var Closure|null Synchronous fixture callback. */
    public static ?Closure $mutation = null;

    /**
     * Perform the configured state transition and return a synthetic response.
     * @param ORequest $request Incoming request.
     * @return string JSON response.
     */
    public function render(ORequest $request): string {
        if (self::$mutation !== null) {
            (self::$mutation)();
        }
        return '{"private":true}';
    }
}
