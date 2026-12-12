<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use InvalidArgumentException;

/**
 * @internal Bounded traversal of JSON already validated by PHP's native parser.
 * Full typed trees or extraction-only scans; no schema or application callbacks.
 */
final class OWebsocketJsonAnalyzer {
    public const DEFAULT_MAX_BYTES = 65536;
    public const DEFAULT_MAX_NODES = 32768;
    private int $offset = 0;
    private int $nodes = 0;
    private ?string $matched = null;

    /**
     * Create traversal state for one validated document only.
     *
     * @param string $message Original validated JSON bytes.
     * @param int $max_nodes Maximum number of value nodes, including containers.
     * @param list<string>|null $path Object-property path in extraction mode, null for a full tree.
     * @return void
     */
    private function __construct(private readonly string $message, private readonly int $max_nodes, private readonly ?array $path = null) {}

    /**
     * Validate syntax first, then preserve value kinds and detect duplicate names.
     * Never return a partial or ambiguous tree. No numeric conversion is performed.
     * Byte limits are checked before native validation and node limits during traversal.
     *
     * @param string $message Original JSON document.
     * @param int $depth Native PHP decoder depth (3..512, like the dispatcher).
     * @param int $max_bytes Positive analysis byte budget.
     * @param int $max_nodes Positive value-node budget.
     * @throws InvalidArgumentException For an invalid analysis configuration.
     * @return OWebsocketJsonValue|OWebsocketJsonAnalysisError Complete value or rejection.
     */
    public static function analyze(string $message, int $depth = 64, int $max_bytes = self::DEFAULT_MAX_BYTES, int $max_nodes = self::DEFAULT_MAX_NODES): OWebsocketJsonValue|OWebsocketJsonAnalysisError {
        $error = self::validate($message, $depth, $max_bytes, $max_nodes);
        if ($error !== null) {
            return $error;
        }
        $result = (new self($message, $max_nodes))->readValue();
        // Extraction-only success is impossible in full-tree mode.
        if ($result === true) {
            throw new \LogicException('Unexpected JSON analysis result.');
        }
        return $result;
    }

    /**
     * Extract a string at an exact object-property path without building value nodes.
     * Still inspect all objects for duplicate decoded names and enforce every budget.
     * No partial result is returned if a later property or value fails analysis.
     *
     * @param string $message Original JSON document.
     * @param list<string> $path Non-empty exact property path, never array indexes.
     * @param int $depth Native PHP decoder depth.
     * @param int $max_bytes Positive analysis byte budget.
     * @param int $max_nodes Positive value-node budget.
     * @throws InvalidArgumentException For invalid path or analysis limits.
     * @return string|OWebsocketJsonAnalysisError|null String, rejection or missing/non-string value.
     */
    public static function extractString(string $message, array $path, int $depth = 64, int $max_bytes = self::DEFAULT_MAX_BYTES, int $max_nodes = self::DEFAULT_MAX_NODES): string|OWebsocketJsonAnalysisError|null {
        if ($path === [] || !array_is_list($path)) {
            throw new InvalidArgumentException('Invalid WebSocket JSON property path.');
        }
        foreach ($path as $name) {
            if (!is_string($name)) {
                throw new InvalidArgumentException('Invalid WebSocket JSON property path.');
            }
        }
        $error = self::validate($message, $depth, $max_bytes, $max_nodes);
        if ($error !== null) {
            return $error;
        }
        $reader = new self($message, $max_nodes, $path);
        $result = $reader->readValue(0);
        return $result instanceof OWebsocketJsonAnalysisError ? $result : $reader->matched;
    }

    /**
     * Validate the input before traversing tokens, without decoding an entire tree.
     * @param string $message Original JSON bytes.
     * @param int $depth Native PHP decoder depth.
     * @param int $max_bytes Positive byte budget.
     * @param int $max_nodes Positive node budget.
     * @throws InvalidArgumentException For invalid limits.
     * @return OWebsocketJsonAnalysisError|null Rejection or successful validation.
     */
    private static function validate(string $message, int $depth, int $max_bytes, int $max_nodes): ?OWebsocketJsonAnalysisError {
        if ($depth < 3 || $depth > 512 || $max_bytes < 1 || $max_nodes < 1) {
            throw new InvalidArgumentException('Invalid WebSocket JSON analysis limits.');
        }
        if (strlen($message) > $max_bytes) {
            return OWebsocketJsonAnalysisError::LimitExceeded;
        }
        return json_validate($message, $depth) ? null : OWebsocketJsonAnalysisError::InvalidJson;
    }

    /**
     * Skip the four whitespace characters permitted by the JSON grammar.
     *
     * @return void
     */
    private function skipWhitespace(): void {
        $this->offset += strspn($this->message, " \t\r\n", $this->offset);
    }

    /**
     * Consume one validated value, checking the node budget before allocating it.
     * All grammar boundaries were checked by json_validate() before traversal.
     *
     * @param int|null $path_index Matched path prefix length, null outside the selected branch.
     * @return OWebsocketJsonValue|OWebsocketJsonAnalysisError|true Tree node, rejection or successful scan.
     */
    private function readValue(?int $path_index = null): OWebsocketJsonValue|OWebsocketJsonAnalysisError|true {
        if ($this->nodes >= $this->max_nodes) {
            return OWebsocketJsonAnalysisError::LimitExceeded;
        }
        $this->nodes++;
        $this->skipWhitespace();
        $character = $this->message[$this->offset];
        if ($this->path !== null && $character !== '{' && $character !== '[') {
            if ($character === '"') {
                $matched = $path_index === count($this->path);
                $value = $this->readString($matched);
                if ($matched) {
                    $this->matched = $value;
                }
            } else {
                // Native validation already checked scalar syntax and boundaries.
                $this->offset += strcspn($this->message, " \t\r\n,]}", $this->offset);
            }
            return true;
        }
        return match ($character) {
            '{' => $this->readObject($path_index),
            '[' => $this->readArray(),
            '"' => new OWebsocketJsonValue(OWebsocketJsonType::String, $this->readString()),
            't' => $this->readLiteral(OWebsocketJsonType::Boolean, true, 4),
            'f' => $this->readLiteral(OWebsocketJsonType::Boolean, false, 5),
            'n' => $this->readLiteral(OWebsocketJsonType::Null, null, 4),
            default => $this->readNumber(),
        };
    }

    /**
     * Consume a validated object, comparing decoded names within this object only.
     * Prefix keys to prevent PHP from converting canonical integer names to integers.
     *
     * @param int|null $path_index Matched path prefix length, or null.
     * @return OWebsocketJsonValue|OWebsocketJsonAnalysisError|true Object, rejection or successful scan.
     */
    private function readObject(?int $path_index): OWebsocketJsonValue|OWebsocketJsonAnalysisError|true {
        $this->offset++;
        $this->skipWhitespace();
        $properties = [];
        if ($this->message[$this->offset] !== '}') {
            do {
                $this->skipWhitespace();
                $name = $this->readString();
                $key = ':' . $name;
                if (isset($properties[$key])) {
                    return OWebsocketJsonAnalysisError::DuplicateProperty;
                }
                $this->skipWhitespace();
                $this->offset++; // colon, already validated
                $next_index = $this->path !== null && $path_index !== null
                    && isset($this->path[$path_index]) && $name === $this->path[$path_index]
                    ? $path_index + 1 : null;
                $value = $this->readValue($next_index);
                if ($value instanceof OWebsocketJsonAnalysisError) {
                    return $value;
                }
                $properties[$key] = $value;
                $this->skipWhitespace();
                $separator = $this->message[$this->offset++];
            } while ($separator === ',');
        } else {
            $this->offset++;
        }
        return $this->path !== null ? true : new OWebsocketJsonValue(OWebsocketJsonType::Object, $properties);
    }

    /**
     * Consume a validated array, preserving list order and empty-list identity.
     *
     * @return OWebsocketJsonValue|OWebsocketJsonAnalysisError|true Array, rejection or successful scan.
     */
    private function readArray(): OWebsocketJsonValue|OWebsocketJsonAnalysisError|true {
        $this->offset++;
        $this->skipWhitespace();
        $items = [];
        if ($this->message[$this->offset] !== ']') {
            do {
                $value = $this->readValue();
                if ($value instanceof OWebsocketJsonAnalysisError) {
                    return $value;
                }
                if ($this->path === null) {
                    $items[] = $value;
                }
                $this->skipWhitespace();
                $separator = $this->message[$this->offset++];
            } while ($separator === ',');
        } else {
            $this->offset++;
        }
        return $this->path !== null ? true : new OWebsocketJsonValue(OWebsocketJsonType::Array, $items);
    }

    /**
     * Find the end of one validated string token, skipping escaped quotes and slashes.
     * Delegate escape decoding, including surrogate pairs, to PHP.
     *
     * @param bool $decode Whether to decode the token or only advance the cursor.
     * @return string|null Decoded token, or null when skipped.
     */
    private function readString(bool $decode = true): ?string {
        $start = $this->offset++;
        do {
            $this->offset += strcspn($this->message, "\"\\", $this->offset);
            if ($this->message[$this->offset] === '"') {
                $this->offset++;
                break;
            }
            $this->offset += 2; // escape introducer and next byte
        } while (true);
        return $decode ? json_decode(substr($this->message, $start, $this->offset - $start), false, 2, JSON_THROW_ON_ERROR) : null;
    }

    /**
     * Consume the exact spelling of a validated number without converting its value.
     *
     * @return OWebsocketJsonValue Number node.
     */
    private function readNumber(): OWebsocketJsonValue {
        $length = strspn($this->message, '0123456789-+.eE', $this->offset);
        $number = substr($this->message, $this->offset, $length);
        $this->offset += $length;
        return new OWebsocketJsonValue(OWebsocketJsonType::Number, $number);
    }

    /**
     * Consume a validated boolean or null literal.
     *
     * @param OWebsocketJsonType $type Literal type.
     * @param bool|null $value Literal value.
     * @param int $length Validated token length.
     * @return OWebsocketJsonValue Literal node.
     */
    private function readLiteral(OWebsocketJsonType $type, bool|null $value, int $length): OWebsocketJsonValue {
        $this->offset += $length;
        return new OWebsocketJsonValue($type, $value);
    }
}
