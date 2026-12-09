<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

/** Lifecycle transitions exposed to application listeners. */
enum OWebsocketLifecycleEvent: string {
    case ConnectionOpened = 'connection_opened';
    case UserAssociated = 'user_associated';
    case UserAuthenticated = 'user_authenticated';
    case UserDisassociated = 'user_disassociated';
    case ConnectionClosed = 'connection_closed';
    case ConnectionError = 'connection_error';
    case SessionRevoked = 'session_revoked';
    case UserRevoked = 'user_revoked';
}
