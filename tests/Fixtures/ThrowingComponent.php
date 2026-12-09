<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures;

use Osumi\OsumiFramework\Web\ORequest;

/** Minimal dispatch fixture, deliberately independent of OFW templates. */
final class ThrowingComponent {
    /**
     * Provide a deterministic response for the message dispatcher.
     *
     * @param ORequest $request Request built from the incoming message.
     * @return string Component response.
     */
    public function render(ORequest $request): string {
        throw new \RuntimeException('internal fixture failure');
    }
}
