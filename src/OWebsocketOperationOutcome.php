<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

/**
 * @internal Stage outcome for protected distribution; not a delivery receipt.
 * These enum cases carry no credentials, payloads, recipient identifiers or exceptions.
 */
enum OWebsocketOperationOutcome {
    case Success;
    case Denied;
    case CallbackFailed;
    case InvalidCallbackResult;
    case Unavailable;
    case Reentrant;
    case Stale;
    case Stopping;
    case TransportFailed;
}
