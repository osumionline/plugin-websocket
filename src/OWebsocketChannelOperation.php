<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

/** Operation evaluated by a contextual channel authorization policy. */
enum OWebsocketChannelOperation: string {
    case Join = 'join';
    case Send = 'send';
}
