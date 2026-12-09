<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Ofw;

use Osumi\OsumiFramework\Core\OComponent;
use Osumi\OsumiFramework\Web\ORequest;

/** A genuine OFW component, using its inherited renderer. */
final class CounterComponent extends OComponent {
    public int $calls = 0;
    public int $number = 0;
    public int $userId = 0;

    /**
     * Read request data and record instance-local state.
     *
     * @param ORequest $request WebSocket request.
     * @return void
     */
    public function run(ORequest $request): void {
        $this->calls++;
        $this->number = $request->getParamInt('number', 0) ?? 0;
        $this->userId = (int) (\Osumi\OsumiFramework\Plugins\OWebsocket::getUserData()['id'] ?? 0);
    }
}
