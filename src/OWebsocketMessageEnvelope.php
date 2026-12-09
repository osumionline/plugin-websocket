<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use InvalidArgumentException;
use JsonException;
use stdClass;

/** @internal Incoming JSON envelope validation, independent of transport and authentication. */
final class OWebsocketMessageEnvelope {
    public const DEFAULT_DEPTH = 64;

    /**
     * Validate the incoming JSON decoder depth before binding the server.
     * Keep a finite depth in all configurations; three allows the minimal envelope.
     * @param array<string,mixed> $config Plugin settings.
     * @throws InvalidArgumentException If max_json_depth is not an integer from 3 to 512.
     * @return int Depth argument for json_decode().
     */
    public static function depthFromConfig(array $config): int {
        $depth = array_key_exists('max_json_depth', $config) ? $config['max_json_depth'] : self::DEFAULT_DEPTH;
        if (!is_int($depth) || $depth < 3 || $depth > 512) {
            throw new InvalidArgumentException('Invalid WebSocket max_json_depth setting (expected an integer between 3 and 512).');
        }
        return $depth;
    }

    /**
     * Validate object shape before converting the parameters to OFW arrays.
     * Malformed JSON, invalid UTF-8 and excessive depth are decoder errors.
     * Keep the existing PHP associative decoding of nested objects and arrays.
     * @param string $message Received application payload.
     * @param int $depth Validated json_decode() depth argument.
     * @return array{action:string,data:array<string,mixed>}|OWebsocketError Valid envelope or rejection reason.
     */
    public static function parse(string $message, int $depth): array|OWebsocketError {
        try {
            $envelope = json_decode($message, false, $depth, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return OWebsocketError::InvalidJson;
        }

        if (!($envelope instanceof stdClass) || !isset($envelope->action, $envelope->data)
            || !is_string($envelope->action) || !($envelope->data instanceof stdClass)) {
            return OWebsocketError::BadRequest;
        }
        $action = trim($envelope->action);
        if ($action === '') {
            return OWebsocketError::BadRequest;
        }

        // The old dispatcher already decoded valid JSON twice. Discard the first
        // tree before converting, rather than holding both representations at once.
        unset($envelope);
        try {
            $data = json_decode($message, true, $depth, JSON_THROW_ON_ERROR)['data'];
        } catch (JsonException) {
            return OWebsocketError::InvalidJson;
        }

        // OFW ORequest::setParams() requires string parameter keys. PHP turns
        // canonical integer property names into integer keys when decoding arrays.
        foreach ($data as $key => $value) {
            if (!is_string($key)) {
                return OWebsocketError::BadRequest;
            }
        }
        return ['action' => $action, 'data' => $data];
    }
}
