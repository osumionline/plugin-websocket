<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures;

use Closure;
use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Web\ORequest;

/** Test-only renderer that inspects the exact typed request. */
final class OriginalJsonComponent {
    public static ?ORequest $last_request = null;
    /** @var (Closure(ORequest): void)|null */
    public static ?Closure $probe = null;

    /**
     * Compare typed values and legacy parameters without converting original numbers.
     * @param ORequest $request Request supplied by the dispatcher.
     * @return string JSON test response.
     */
    public function render(ORequest $request): string {
        self::$last_request = $request;
        $data = OWebsocket::getOriginalJson($request)?->getProperty('data');
        if (self::$probe !== null) {
            (self::$probe)($request);
        }
        return json_encode([
            'typed' => $data !== null,
            'object' => $data?->getProperty('object')?->type->value,
            'list' => $data?->getProperty('list')?->type->value,
            'number' => $data?->getProperty('number')?->getNumber(),
            'string' => $data?->getProperty('string')?->getString(),
            'null' => $data?->getProperty('null')?->type->value,
            'boolean' => $data?->getProperty('boolean')?->getBoolean(),
            'missing' => $data?->getProperty('missing') === null,
            'legacyEmpty' => ($request->getParams()['object'] ?? null) === [] && ($request->getParams()['list'] ?? null) === [],
        ], JSON_THROW_ON_ERROR);
    }
}
