<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network;

use Osumi\OsumiFramework\Plugins\OWebsocket;
use RuntimeException;

/** Test-only one-slot mailbox in the private fixture directory, not a durable queue. */
final class ExternalScenario {
    /**
     * Register a simulated external source before start(). The producer is the
     * parent test process; no incoming WebSocket action triggers the source.
     * @param string $root Private temporary directory shared with the producer.
     * @return int Application timer handle.
     */
    public static function register(string $root): int {
        $path = $root . '/external-command';
        return OWebsocket::addEventSource(0.02, static function (int $limit) use ($path): array {
            if (OWebsocket::getCurrentConnectionId() !== null || $limit !== 1) {
                throw new RuntimeException('Unexpected external poll context.');
            }
            clearstatcache(true, $path);
            if (!is_file($path)) {
                return [];
            }
            $command = file_get_contents($path, false, null, 0, 64);
            if (!in_array($command, ['notify', 'revoke-first', 'stop'], true)) {
                throw new RuntimeException('Unexpected external fixture command.');
            }
            return [$command];
        }, static function (mixed $command) use ($path): void {
            if (OWebsocket::getCurrentConnectionId() !== null) {
                throw new RuntimeException('Unexpected external handler context.');
            }
            switch ($command) {
                case 'notify':
                    OWebsocket::sendToChannels(['room:12', 'room:25', 'room:12'], '{"event":"room.updated"}');
                    OWebsocket::sendToUser(7, '{"event":"account.updated"}');
                    break;
                case 'revoke-first':
                    // Update the synthetic authoritative validator state BEFORE eviction.
                    OutboundProbeComponent::$expired = true;
                    if (OWebsocket::revokeSession(7, 'fixture-a') !== 2) {
                        throw new RuntimeException('Unexpected external revocation count.');
                    }
                    break;
                case 'stop':
                    break;
                default:
                    throw new RuntimeException('Unexpected external fixture command.');
            }
            // Single-producer test mailbox only. Remove before the barrier so
            // the next publication cannot race the previous command's removal.
            if (!unlink($path)) {
                throw new RuntimeException('Cannot consume fixture command.');
            }
            if ($command === 'stop') {
                if (!OWebsocket::stop()) {
                    throw new RuntimeException('Unexpected external stop state.');
                }
                return;
            }
            // Public, content-free test barrier: proves all preceding protected
            // sends have completed, including the absence of an unexpected push.
            OWebsocket::broadcast('{"event":"external-barrier"}');
        }, 1);
    }
}
