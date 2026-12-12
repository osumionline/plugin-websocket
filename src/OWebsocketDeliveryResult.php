<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

/** Immutable aggregate of one protected channel distribution; never a receipt. */
final readonly class OWebsocketDeliveryResult {
    public int $authorized;
    public int $unprocessed;
    public bool $aborted;

    /**
     * Store only aggregate counters; no recipient data, payload or exceptions.
     * @internal Constructed by the protected channel distribution engine.
     * @param int $candidates Unique registered sockets in the original snapshot.
     * @param int $accepted Transport send calls completed without throwing.
     * @param int $denied Recipients with a legitimate credential or policy denial.
     * @param int $skipped Recipients whose original snapshot is no longer usable.
     * @param int $authenticationFailures Recipients with technical validation failures.
     * @param int $authorizationFailures Recipients with technical policy failures and no usable authorization.
     * @param int $transportFailures Recipients whose send call threw.
     * @param int $authorizationAttemptFailures Failed policy invocations, including recovered failures.
     * @param OWebsocketDeliveryAbortReason|null $abortReason Batch interruption or preflight failure.
     */
    public function __construct(
        public int $candidates,
        public int $accepted,
        public int $denied,
        public int $skipped,
        public int $authenticationFailures,
        public int $authorizationFailures,
        public int $transportFailures,
        public int $authorizationAttemptFailures,
        public ?OWebsocketDeliveryAbortReason $abortReason
    ) {
        $this->authorized = $accepted + $transportFailures;
        $this->unprocessed = $candidates - $accepted - $denied - $skipped
            - $authenticationFailures - $authorizationFailures - $transportFailures;
        $this->aborted = $abortReason !== null;
    }
}
