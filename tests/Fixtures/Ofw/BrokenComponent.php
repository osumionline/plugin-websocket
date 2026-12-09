<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Ofw;

use Osumi\OsumiFramework\Core\OComponent;
use Osumi\OsumiFramework\Web\ORequest;
use RuntimeException;

/** Real OFW component whose action fails. */
final class BrokenComponent extends OComponent {
    /**
     * Simulate an application failure.
     *
     * @param ORequest $request WebSocket request.
     * @throws RuntimeException Always, for this fixture.
     * @return void
     */
    public function run(ORequest $request): void {
        throw new RuntimeException('fixture-private-error');
    }
}
