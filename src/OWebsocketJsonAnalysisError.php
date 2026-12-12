<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

/** @internal Analysis outcomes; not new dispatcher error codes. */
enum OWebsocketJsonAnalysisError: string {
    case InvalidJson = 'invalid_json';
    case DuplicateProperty = 'duplicate_property';
    case LimitExceeded = 'limit_exceeded';
}
