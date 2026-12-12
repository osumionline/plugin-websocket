<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

/** Stable, sanitized reasons why a protected channel batch could not finish. */
enum OWebsocketDeliveryAbortReason: string {
    case Stopping = 'stopping';
    case Reentrant = 'reentrant';
    case InvalidJson = 'invalid_json';
    case MissingAuthorizer = 'missing_authorizer';
    case MissingValidator = 'missing_validator';
    case PolicyChanged = 'policy_changed';
    case ValidatorChanged = 'validator_changed';
    case RegistryChanged = 'registry_changed';
}
