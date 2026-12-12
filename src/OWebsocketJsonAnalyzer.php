<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use InvalidArgumentException;

/**
 * @internal Bounded traversal of JSON already validated by PHP's native parser.
 * No dispatcher integration, schema validation or application callbacks.
 */
final class OWebsocketJsonAnalyzer {
    public const DEFAULT_MAX_BYTES = 65536;
    public const DEFAULT_MAX_NODES = 32768;
    private int $offset = 0;
    private int $nodes = 0;

    /**
     * Create traversal state for one validated document only.
     *
     * @param string $message Original validated JSON bytes.
     * @param int $max_nodes Maximum number of value nodes, including containers.
     * @return void
     */
    private function __construct(private readonly string $message, private readonly int $max_nodes) {}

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
        if ($depth < 3 || $depth > 512 || $max_bytes < 1 || $max_nodes < 1) {
            throw new InvalidArgumentException('Invalid WebSocket JSON analysis limits.');
        }
        if (strlen($message) > $max_bytes) {
            return OWebsocketJsonAnalysisError::LimitExceeded;
        }
        if (!json_validate($message, $depth)) {
            return OWebsocketJsonAnalysisError::InvalidJson;
        }
        return (new self($message, $max_nodes))->readValue();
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
     * @return OWebsocketJsonValue|OWebsocketJsonAnalysisError Value or rejection.
     */
    private function readValue(): OWebsocketJsonValue|OWebsocketJsonAnalysisError {
        if ($this->nodes >= $this->max_nodes) {
            return OWebsocketJsonAnalysisError::LimitExceeded;
        }
        $this->nodes++;
        $this->skipWhitespace();
        return match ($this->message[$this->offset]) {
            '{' => $this->readObject(),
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
     * @return OWebsocketJsonValue|OWebsocketJsonAnalysisError Object or rejection.
     */
    private function readObject(): OWebsocketJsonValue|OWebsocketJsonAnalysisError {
        $this->offset++;
        $this->skipWhitespace();
        $properties = [];
        if ($this->message[$this->offset] !== '}') {
            do {
                $this->skipWhitespace();
                $key = ':' . $this->readString();
                if (isset($properties[$key])) {
                    return OWebsocketJsonAnalysisError::DuplicateProperty;
                }
                $this->skipWhitespace();
                $this->offset++; // colon, already validated
                $value = $this->readValue();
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
        return new OWebsocketJsonValue(OWebsocketJsonType::Object, $properties);
    }

    /**
     * Consume a validated array, preserving list order and empty-list identity.
     *
     * @return OWebsocketJsonValue|OWebsocketJsonAnalysisError Array or rejection.
     */
    private function readArray(): OWebsocketJsonValue|OWebsocketJsonAnalysisError {
        $this->offset++;
        $this->skipWhitespace();
        $items = [];
        if ($this->message[$this->offset] !== ']') {
            do {
                $value = $this->readValue();
                if ($value instanceof OWebsocketJsonAnalysisError) {
                    return $value;
                }
                $items[] = $value;
                $this->skipWhitespace();
                $separator = $this->message[$this->offset++];
            } while ($separator === ',');
        } else {
            $this->offset++;
        }
        return new OWebsocketJsonValue(OWebsocketJsonType::Array, $items);
    }

    /**
     * Find the end of one validated string token, skipping escaped quotes and slashes.
     * Delegate escape decoding, including surrogate pairs, to PHP.
     *
     * @return string Decoded string token.
     */
    private function readString(): string {
        $start = $this->offset++;
        do {
            $this->offset += strcspn($this->message, "\"\\", $this->offset);
            if ($this->message[$this->offset] === '"') {
                $this->offset++;
                break;
            }
            $this->offset += 2; // escape introducer and next byte
        } while (true);
        return json_decode(substr($this->message, $start, $this->offset - $start), false, 2, JSON_THROW_ON_ERROR);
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
