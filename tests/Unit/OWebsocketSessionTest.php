<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\OWebsocketHandler;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\EchoComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\WebsocketTestCase;

/** Regression coverage of connection-local credentials and metadata. */
final class OWebsocketSessionTest extends WebsocketTestCase {
    /**
     * Two sockets belonging to the same user retain separate credentials.
     * Replaces the legacy shared-token characterization.
     * @return void
     */
    public function testSameUserKeepsIndependentTokens(): void {
        $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-a');
        $this->connect(2);
        OWebsocket::setUserData(7, 'fixture-b');
        self::assertSame('fixture-b', OWebsocket::getUserData()['token']);
        OWebsocket::setCurrentConnectionId(1);
        self::assertSame('fixture-a', OWebsocket::getUserData()['token']);
        OWebsocket::setCurrentConnectionId(2);
        self::assertSame('fixture-b', OWebsocket::getUserData()['token']);
    }

    /**
     * An explicit user lookup preserves shared metadata but cannot select a token.
     * @return void
     */
    public function testExplicitUserLookupDoesNotExposeSessionToken(): void {
        $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-a', ['name' => 'Fixture', 'token' => 'ignored']);
        $this->connect(2);
        OWebsocket::setUserData(7, 'fixture-b', ['name' => 'Updated', 'id' => 999]);
        OWebsocket::setCurrentConnectionId(null);
        self::assertSame(['id' => 7, 'name' => 'Updated'], OWebsocket::getUserData(7));
        self::assertNull(OWebsocket::getUserData());
        self::assertNull(OWebsocket::getUserData(999));
        OWebsocket::setCurrentConnectionId(1);
        self::assertSame(['id' => 7, 'name' => 'Updated'], OWebsocket::getUserData(7));
        self::assertSame('fixture-a', OWebsocket::getUserData()['token']);
    }

    /**
     * Connection metadata must not be inherited from another session of a user.
     * @return void
     */
    public function testSessionMetadataIsIsolated(): void {
        $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-a', ['scope' => 'first', 'private' => 'first-only']);
        $this->connect(2);
        OWebsocket::setUserData(7, 'fixture-b', ['scope' => 'second']);
        self::assertSame(['id' => 7, 'token' => 'fixture-b', 'scope' => 'second'], OWebsocket::getUserData());
        OWebsocket::setCurrentConnectionId(1);
        self::assertSame(['id' => 7, 'token' => 'fixture-a', 'scope' => 'first', 'private' => 'first-only'], OWebsocket::getUserData());
        OWebsocket::setUserData(7, 'fixture-a', ['scope' => 'updated']);
        self::assertSame(['id' => 7, 'token' => 'fixture-a', 'scope' => 'updated', 'private' => 'first-only'], OWebsocket::getUserData());
        OWebsocket::setCurrentConnectionId(2);
        self::assertSame('second', OWebsocket::getUserData()['scope']);
    }

    /**
     * Rotating a token or changing identity replaces old connection metadata.
     * @return void
     */
    public function testCredentialChangeResetsSessionMetadata(): void {
        $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-a', ['old' => true]);
        OWebsocket::setUserData(7, 'fixture-new', ['new' => true]);
        self::assertSame(['id' => 7, 'token' => 'fixture-new', 'new' => true], OWebsocket::getUserData());
        OWebsocket::setUserData(8, 'fixture-new', ['other' => true]);
        self::assertSame(['id' => 8, 'token' => 'fixture-new', 'other' => true], OWebsocket::getUserData());
        self::assertNull(OWebsocket::getUserData(7));
    }

    /**
     * Removing one socket leaves the other credential and user index intact.
     * @return void
     */
    public function testDisconnectDoesNotChangeOtherSession(): void {
        OWebsocket::setValidateMethod(static fn (string $token): ?array => $token === 'fixture-b' ? ['id' => 7] : null);
        $first = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-a');
        $second = $this->connect(2);
        OWebsocket::setUserData(7, 'fixture-b');
        (new OWebsocketHandler())->onClose($first);
        self::assertSame('fixture-b', OWebsocket::getUserData()['token']);
        OWebsocket::sendToUser(7, '{}');
        self::assertSame([], $first->messages);
        self::assertSame(['{}'], $second->messages);
        OWebsocket::removeConnection();
        self::assertNull(OWebsocket::getUserData(7));
    }

    /**
     * Reused resource identifiers cannot inherit an old session's credentials.
     * @return void
     */
    public function testReusedIdentifierStartsAnonymous(): void {
        $old = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-a', ['secret' => 'fixture-data']);
        $handler = new OWebsocketHandler();
        $handler->onClose($old);
        $new = $this->connect(1);
        $handler->onClose($old);
        self::assertNull(OWebsocket::getUserData());
        self::assertFalse(OWebsocket::hasUserData());
        self::assertFalse(OWebsocket::isAuthenticated());
        OWebsocket::send('{}');
        self::assertSame(['{}'], $new->messages);
    }

    /**
     * Protected actions must validate their own token, not another user's session.
     * @return void
     */
    public function testProtectedActionsUseTheirOwnCredentials(): void {
        $first = $this->connect(1);
        OWebsocket::setUserData(7, 'valid');
        $second = $this->connect(2);
        OWebsocket::setUserData(7, 'expired');
        OWebsocket::setValidateMethod(static fn (string $token): ?array => $token === 'valid' ? ['id' => 7] : null);
        OWebsocketAction::register('private', EchoComponent::class, true);
        OWebsocket::handleMessage('{"action":"private","data":{}}');
        self::assertSame(['status' => 'error', 'error' => 'unauthorized'], json_decode($second->messages[0], true, 512, JSON_THROW_ON_ERROR));
        OWebsocket::setCurrentConnectionId(1);
        self::assertTrue(OWebsocket::isAuthenticated());
        OWebsocket::handleMessage('{"action":"private","data":{"value":1}}');
        self::assertSame(['status' => 'ok', 'data' => ['value' => 1]], json_decode($first->messages[0], true, 512, JSON_THROW_ON_ERROR));
        OWebsocket::setCurrentConnectionId(2);
        self::assertFalse(OWebsocket::isAuthenticated());
        self::assertSame('expired', OWebsocket::getUserData()['token']);
    }

    /**
     * Authenticated broadcast validates each connection, not a shared user token.
     * @return void
     */
    public function testBroadcastEligibilityUsesEachSocketToken(): void {
        OWebsocket::setValidateMethod(static fn (string $token): ?array => $token === 'fixture-a' ? ['id' => 7] : null);
        $first = $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-a');
        $second = $this->connect(2);
        OWebsocket::setUserData(7, '');
        $anonymous = $this->connect(3);
        OWebsocket::broadcastAuthenticated('{}');
        self::assertSame(['{}'], $first->messages);
        self::assertSame([], $second->messages);
        self::assertSame([], $anonymous->messages);
    }

    /**
     * Diagnostic output includes identifiers, never raw credentials or metadata.
     * Replaces the legacy token-exposure characterization.
     * @return void
     */
    public function testDebugDoesNotExposeCredentialsOrMetadata(): void {
        $this->connect(1);
        OWebsocket::setUserData(7, 'fixture-secret-a', ['private' => 'fixture-metadata-a']);
        $this->connect(2);
        OWebsocket::setUserData(7, 'fixture-secret-b', ['private' => 'fixture-metadata-b']);
        $json = OWebsocket::getDebugInfo();
        foreach (['fixture-secret-a', 'fixture-secret-b', 'fixture-metadata-a', 'fixture-metadata-b'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
        $state = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['id' => 7, 'connections' => [1, 2]], $state['users'][7]);
        self::assertSame(['id' => 1, 'user_id' => 7, 'is_open' => true], $state['connections'][1]);
        self::assertSame(['id' => 2, 'user_id' => 7, 'is_open' => true], $state['connections'][2]);
    }
}
