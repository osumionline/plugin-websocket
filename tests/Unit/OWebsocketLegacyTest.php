<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\EchoComponent;
use PHPUnit\Framework\Attributes\Group;

/** Temporary characterization of known defects; these expectations must change when fixed. */
#[Group('legacy')]
final class OWebsocketLegacyTest extends WebsocketTestCase {
    /**
     * Characterize WS-04: a second session overwrites the first session token.
     *
     * @return void
     */
    public function testSharedTokenIsOverwritten(): void {
        $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-a');
        $this->connect(2);
        OWebsocket::setUserData(7, 'fixture-b');
        OWebsocket::setCurrentConnectionId(1);
        self::assertSame('fixture-b', OWebsocket::getUserData()['token']);
    }

    /**
     * Characterize WS-04: broadcast checks association, not token validity.
     *
     * @return void
     */
    public function testAuthenticatedBroadcastIgnoresRevocation(): void {
        $connection = $this->connect(1);
        OWebsocket::setValidateMethod(static fn (string $token): ?array => null);
        OWebsocket::setUserData(7, 'revoked-fixture');
        self::assertFalse(OWebsocket::isAuthenticated());
        OWebsocket::broadcastAuthenticated('{}');
        self::assertSame(['{}'], $connection->messages);
    }

    /**
     * Characterize WS-04: a protected action validates the same token twice.
     *
     * @return void
     */
    public function testDoubleValidation(): void {
        $this->connect(1);
        $calls = 0;
        OWebsocket::setValidateMethod(static function (string $token) use (&$calls): ?array {
            $calls++;
            return ['id' => 7];
        });
        OWebsocket::setUserData(7, 'fixture-token');
        OWebsocketAction::register('private', EchoComponent::class, true);
        OWebsocket::handleMessage('{"action":"private","data":{}}');
        self::assertSame(2, $calls);
    }

    /**
     * Characterize WS-07: diagnostic output currently includes credentials.
     *
     * @return void
     */
    public function testDebugIncludesToken(): void {
        $this->connect(1);
        OWebsocket::setUserData(7, 'fake-secret-never-real');
        self::assertStringContainsString('fake-secret-never-real', OWebsocket::getDebugInfo());
    }

    /**
     * Characterize WS-06: empty JSON arrays are accepted as objects.
     *
     * @return void
     */
    public function testEmptyArrayAcceptedAsData(): void {
        $connection = $this->connect(1);
        OWebsocketAction::register('echo', EchoComponent::class);
        OWebsocket::handleMessage('{"action":"echo","data":[]}');
        self::assertSame('ok', json_decode($connection->messages[0], true, 512, JSON_THROW_ON_ERROR)['status']);
    }
}
