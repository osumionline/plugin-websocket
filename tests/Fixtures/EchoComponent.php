<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures;

use Osumi\OsumiFramework\Web\ORequest;

/** Minimal dispatch fixture, deliberately independent of OFW templates. */
final class EchoComponent {
    /**
     * Provide a deterministic response for the message dispatcher.
     *
     * @param ORequest $request Request built from the incoming message.
     * @return string Component response.
     */
    public function render(ORequest $request): string {
        return json_encode(['status' => 'ok', 'data' => $request->getParams()], JSON_THROW_ON_ERROR);
    }
}
