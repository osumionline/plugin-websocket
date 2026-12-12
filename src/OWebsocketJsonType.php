<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

/** @internal Original JSON value kinds, independent of PHP coercion. */
enum OWebsocketJsonType: string {
    case Object = 'object';
    case Array = 'array';
    case String = 'string';
    case Number = 'number';
    case Boolean = 'boolean';
    case Null = 'null';
}
