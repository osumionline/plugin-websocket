<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use InvalidArgumentException;

/** @internal Immutable, bounded policy for extracting a dispatcher error correlation ID. */
final readonly class OWebsocketErrorCorrelation {
    /** @var list<string> */
    private array $path;
    /**
     * Select an exact path in the original JSON object hierarchy.
     * Only bounded ASCII identifiers are reflected, never arbitrary values.
     *
     * @param list<string> $path One to eight exact, non-empty UTF-8 property names.
     * @param int $max_length Maximum identifier length in bytes (1..128).
     * @throws InvalidArgumentException For invalid path or length.
     * @return void
     */
    public function __construct(array $path, private int $max_length) {
        if (!array_is_list($path) || $path === [] || count($path) > 8 || $max_length < 1 || $max_length > 128) {
            throw new InvalidArgumentException('Invalid WebSocket error correlation policy.');
        }
        $names = [];
        foreach ($path as $name) {
            if (!is_string($name) || $name === '' || strlen($name) > 128 || preg_match('//u', $name) !== 1) {
                throw new InvalidArgumentException('Invalid WebSocket error correlation path.');
            }
            $names[] = $name; // Detach any caller-owned array element references.
        }
        $this->path = $names;
    }

    /**
     * Return a safe, unambiguous ID or null without changing dispatch semantics.
     * A duplicate anywhere in the document or any analysis limit suppresses correlation.
     *
     * @param string $message Original JSON document.
     * @param int $depth Incoming decoder depth.
     * @return string|null Validated identifier, or null when unavailable.
     */
    public function extract(string $message, int $depth): ?string {
        $value = OWebsocketJsonAnalyzer::extractString($message, $this->path, $depth);
        return $this->validateIdentifier(is_string($value) ? $value : null);
    }

    /**
     * Extract from an already analyzed, unambiguous tree without scanning JSON again.
     * @param OWebsocketJsonValue $original Complete original JSON root.
     * @return string|null Validated identifier or null.
     */
    public function extractFromValue(OWebsocketJsonValue $original): ?string {
        $node = $original;
        foreach ($this->path as $name) {
            $node = $node?->getProperty($name);
        }
        return $this->validateIdentifier($node?->getString());
    }

    /**
     * Apply the same identifier constraints to both extraction paths.
     * @param string|null $value Candidate decoded string.
     * @return string|null Validated identifier or null.
     */
    private function validateIdentifier(?string $value): ?string {
        if ($value === null || strlen($value) > $this->max_length
            || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]*\z/', $value) !== 1) {
            return null;
        }
        return $value;
    }
}
