<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\EchoComponent;
use InvalidArgumentException;

/** Regression coverage of the public action registry. */
final class OWebsocketActionTest extends WebsocketTestCase {
    /**
     * Register a public action and preserve its definition.
     *
     * @return void
     */
    public function testRegisterPublicAction(): void {
        OWebsocketAction::register(' ping ', ' ' . EchoComponent::class . ' ');
        self::assertSame(['action' => 'ping', 'component_class' => EchoComponent::class, 'protected' => false], OWebsocketAction::get('ping'));
    }

    /**
     * Register a protected action.
     *
     * @return void
     */
    public function testRegisterProtectedAction(): void {
        OWebsocketAction::register('private', EchoComponent::class, true);
        self::assertTrue(OWebsocketAction::get('private')['protected']);
    }

    /**
     * Reject duplicate normalized action names.
     *
     * @return void
     */
    public function testRejectDuplicateAction(): void {
        OWebsocketAction::register('ping', EchoComponent::class);
        $this->expectException(InvalidArgumentException::class);
        OWebsocketAction::register(' ping ', EchoComponent::class);
    }

    /**
     * Reject whitespace-only action names.
     *
     * @return void
     */
    public function testRejectEmptyAction(): void {
        $this->expectException(InvalidArgumentException::class);
        OWebsocketAction::register('  ', EchoComponent::class);
    }

    /**
     * Reject whitespace-only component class names.
     *
     * @return void
     */
    public function testRejectEmptyClass(): void {
        $this->expectException(InvalidArgumentException::class);
        OWebsocketAction::register('ping', ' ');
    }

    /**
     * Return null for an unregistered action.
     *
     * @return void
     */
    public function testGetMissingAction(): void {
        self::assertFalse(OWebsocketAction::exists('missing'));
        self::assertNull(OWebsocketAction::get('missing'));
    }

    /**
     * Clear all registered actions explicitly.
     *
     * @return void
     */
    public function testClearRegistry(): void {
        OWebsocketAction::register('one', EchoComponent::class);
        OWebsocketAction::register('two', EchoComponent::class, true);
        self::assertSame(['one', 'two'], array_keys(OWebsocketAction::getAll()));
        OWebsocketAction::clear();
        self::assertSame([], OWebsocketAction::getAll());
    }
}
