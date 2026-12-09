<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use RuntimeException;

/** @internal Abort processing of the current transport chunk without leaking payloads. */
final class OWebsocketInboundViolation extends RuntimeException {
    /**
     * Describe a fixed policy violation or an already retired connection.
     * @param string $reason Stable lifecycle reason, never input data.
     * @param int $close_code Protocol close code, or zero to stop processing silently.
     * @return void
     */
    public function __construct(public readonly string $reason, public readonly int $close_code) {
        parent::__construct($reason, $close_code);
    }
}
