<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use InvalidArgumentException;

/** Immutable, bounded application metadata for one protected distribution. */
final readonly class OWebsocketChannelContext {
    public const MAX_FIELDS = 32;
    public const MAX_KEY_BYTES = 64;
    public const MAX_STRING_BYTES = 1024;
    public const MAX_CONTENT_BYTES = 4096;

    /** @var array<string, string|int|float|bool|null> */
    private array $values;

    /**
     * Copy scalar metadata by value, excluding objects, arrays and references.
     * The content budget counts key/string bytes and eight bytes per other value;
     * it is not a bound on PHP object overhead or memory used by application callbacks.
     * @param array<string, string|int|float|bool|null> $values Application metadata.
     * @throws InvalidArgumentException If a field or budget is invalid.
     */
    public function __construct(array $values = []) {
        if (count($values) > self::MAX_FIELDS) {
            throw new InvalidArgumentException('WebSocket channel context field limit exceeded.');
        }
        $copy = [];
        $bytes = 0;
        foreach ($values as $key => $value) {
            if (!is_string($key) || strlen($key) > self::MAX_KEY_BYTES
                || preg_match('/\A[A-Za-z][A-Za-z0-9._:-]*\z/', $key) !== 1) {
                throw new InvalidArgumentException('Invalid WebSocket channel context field name.');
            }
            if ((!is_scalar($value) && $value !== null) || (is_float($value) && !is_finite($value))
                || (is_string($value) && strlen($value) > self::MAX_STRING_BYTES)) {
                throw new InvalidArgumentException('Invalid WebSocket channel context field value.');
            }
            $bytes += strlen($key) + (is_string($value) ? strlen($value) : 8);
            if ($bytes > self::MAX_CONTENT_BYTES) {
                throw new InvalidArgumentException('WebSocket channel context content limit exceeded.');
            }
            $copy[$key] = $value;
        }
        $this->values = $copy;
    }

    /**
     * Distinguish an absent field from an explicitly null value.
     * @param string $key Exact application field name.
     * @return bool Whether the field is present.
     */
    public function has(string $key): bool {
        return array_key_exists($key, $this->values);
    }

    /**
     * Read a value without coercion.
     * @param string $key Exact application field name.
     * @return string|int|float|bool|null Value, or null if absent.
     */
    public function get(string $key): string|int|float|bool|null {
        return $this->values[$key] ?? null;
    }

    /**
     * Return a copy-on-write map of the scalar metadata.
     * @return array<string, string|int|float|bool|null> Context fields.
     */
    public function getValues(): array {
        return $this->values;
    }
}
