<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network;

use RuntimeException;

/** Minimal bounded test peer: local handshake and controlled masked frames. */
final class LocalClient {
    /** @var resource|null */
    private mixed $stream = null;

    /**
     * Connect and verify the actual RFC 6455 upgrade response.
     * @param LocalServer $server Server fixture.
     * @param list<string>|null $origins Header values; null uses the fixture default, [] omits Origin.
     * @return void
     */
    public function __construct(LocalServer $server, ?array $origins = null) {
        $this->stream = $server->connect();
        try {
            $key = self::writeHandshake($this->stream, $server->port, origins: $origins);
            $header = '';
            while (!str_ends_with($header, "\r\n\r\n")) {
                if (strlen($header) >= 8192) {
                    throw new RuntimeException('Unexpectedly large handshake response.');
                }
                $line = fgets($this->stream, 8192);
                if ($line === false) {
                    throw new RuntimeException('No complete handshake: ' . $server->output());
                }
                $header .= $line;
            }
            $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            if (!preg_match('/^HTTP\/1\.[01] 101\b/', $header) ||
                !preg_match('/^Sec-WebSocket-Accept:\s*' . preg_quote($accept, '/') . '\s*$/mi', $header)) {
                throw new RuntimeException('Invalid upgrade response: ' . $header);
            }
        } catch (\Throwable $e) {
            $this->close();
            throw $e;
        }
    }

    /**
     * Send a browser-like upgrade request.
     * @param resource $stream TCP connection.
     * @param int $port Local WebSocket port.
     * @param string $path HTTP request path.
     * @param string $host HTTP request host.
     * @param list<string>|null $origins Header values; null uses the fixture default, [] omits Origin.
     * @return string Random handshake key.
     */
    public static function writeHandshake($stream, int $port, string $path = '/fixture', string $host = 'localhost', ?array $origins = null): string {
        $key = base64_encode(random_bytes(16));
        $origin_headers = '';
        foreach ($origins ?? ['https://void.example.test:8443'] as $origin) {
            $origin_headers .= "Origin: $origin\r\n";
        }
        self::writeAll($stream, "GET $path HTTP/1.1\r\nHost: $host:$port\r\n"
            . "Upgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\n"
            . "Sec-WebSocket-Version: 13\r\n" . $origin_headers . "\r\n");
        return $key;
    }

    /**
     * Send an action and decode the next text response.
     * @param string $action Action name.
     * @param array<string,mixed> $data Request parameters.
     * @return array<string,mixed> Response object.
     */
    public function request(string $action, array $data = []): array {
        return $this->rawRequest(json_encode(['action' => $action, 'data' => (object) $data], JSON_THROW_ON_ERROR));
    }

    /**
     * Send arbitrary small text and receive its JSON response.
     * @param string $payload Text message.
     * @return array<string,mixed> Response object.
     */
    public function rawRequest(string $payload): array {
        $this->sendFrame(1, $payload);
        return $this->receiveJson();
    }

    /**
     * Read an unsolicited JSON text frame without sending a request.
     * @return array<string,mixed> Decoded response or server event.
     */
    public function receiveJson(): array {
        [$opcode, $response] = $this->readFrame();
        if ($opcode !== 1) {
            throw new RuntimeException('Expected a text frame; received opcode ' . $opcode);
        }
        $decoded = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('Expected a JSON response object.');
        }
        return $decoded;
    }

    /**
     * Send a protocol ping and verify its corresponding pong payload.
     * @param string $payload Ping payload.
     * @return string Pong payload.
     */
    public function ping(string $payload): string {
        $this->sendFrame(9, $payload);
        [$opcode, $response] = $this->readFrame();
        if ($opcode !== 10) {
            throw new RuntimeException('Expected protocol pong; received opcode ' . $opcode);
        }
        return $response;
    }

    /**
     * Receive a server protocol ping without automatically responding.
     * @return string Ping payload.
     */
    public function receivePing(): string {
        [$opcode, $payload] = $this->readFrame();
        if ($opcode !== 9) {
            throw new RuntimeException('Expected a server ping frame; received opcode ' . $opcode);
        }
        return $payload;
    }

    /**
     * Reply with a masked pong control frame.
     * @param string $payload Echo of the server ping (or intentionally wrong test payload).
     * @return void
     */
    public function pong(string $payload): void {
        $this->sendFrame(10, $payload);
    }

    /**
     * Read a WebSocket close frame without sending another application request.
     * @return int Close status code.
     */
    public function receiveCloseCode(): int {
        [$opcode, $payload] = $this->readFrame();
        if ($opcode !== 8 || strlen($payload) < 2) {
            throw new RuntimeException('Expected a close frame with status code.');
        }
        return unpack('ncode', substr($payload, 0, 2))['code'];
    }

    /**
     * Abruptly close this test TCP connection, without a WebSocket close frame.
     * @return void
     */
    public function close(): void {
        if (is_resource($this->stream)) {
            fclose($this->stream);
            $this->stream = null;
        }
    }

    /**
     * Send one bounded masked client frame, including continuation frames.
     * @param int $opcode Frame type.
     * @param string $payload Payload bytes.
     * @param bool $final FIN flag.
     * @return void
     */
    public function sendFrame(int $opcode, string $payload, bool $final = true): void {
        $this->sendFrames([[$opcode, $payload, $final]]);
    }

    /**
     * Write several frames in one bounded transport write.
     * @param list<array{int,string,bool}> $frames Frame descriptions.
     * @return void
     */
    public function sendFrames(array $frames): void {
        $wire = '';
        foreach ($frames as [$opcode, $payload, $final]) {
            if (strlen($payload) > 65535) {
                throw new RuntimeException('Fixture frame too large.');
            }
            $wire .= self::maskedFrame($opcode, $final, strlen($payload), $payload);
        }
        if (strlen($wire) > 131072) {
            throw new RuntimeException('Fixture batch too large.');
        }
        self::writeAll($this->stream, $wire);
    }

    /**
     * Send a declared large frame with only a short prefix of its body. The
     * server must reject its declared length without waiting for the full body.
     * @param int $declared Declared payload size (at most one MiB in this fixture).
     * @param string $prefix Partial payload.
     * @return void
     */
    public function sendPartialFrame(int $declared, string $prefix): void {
        if ($declared <= strlen($prefix) || $declared > 1048576 || strlen($prefix) > 256) {
            throw new RuntimeException('Invalid partial fixture frame.');
        }
        self::writeAll($this->stream, self::maskedFrame(1, true, $declared, $prefix));
    }

    /**
     * Build a masked fixture frame or partial frame, with an RFC6455 length header.
     * @param int $opcode Frame type.
     * @param bool $final FIN flag.
     * @param int $declared Declared payload size.
     * @param string $payload Actual bytes to send.
     * @return string Bounded encoded frame.
     */
    private static function maskedFrame(int $opcode, bool $final, int $declared, string $payload): string {
        $mask = random_bytes(4);
        $masked = $payload ^ substr(str_repeat($mask, (int) ceil(strlen($payload) / 4)), 0, strlen($payload));
        $length = $declared <= 125 ? chr(0x80 | $declared)
            : ($declared <= 65535 ? chr(0x80 | 126) . pack('n', $declared) : chr(0x80 | 127) . pack('NN', 0, $declared));
        return chr(($final ? 0x80 : 0) | $opcode) . $length . $mask . $masked;
    }

    /**
     * Receive one bounded, unmasked and unfragmented server frame.
     * @return array{int,string} Opcode and payload.
     */
    private function readFrame(): array {
        $header = $this->readExact(2);
        $first = ord($header[0]);
        $second = ord($header[1]);
        if (($first & 0xF0) !== 0x80 || ($second & 0x80) !== 0) {
            throw new RuntimeException('Unsupported server frame flags.');
        }
        $length = $second & 0x7F;
        if ($length === 126) {
            $length = unpack('nlength', $this->readExact(2))['length'];
        } elseif ($length === 127) {
            throw new RuntimeException('Unexpectedly large test frame.');
        }
        if ($length > 4096) {
            throw new RuntimeException('Test response exceeds fixture limit.');
        }
        return [$first & 0x0F, $this->readExact($length)];
    }

    /**
     * Read exactly the requested number of bytes, or fail on EOF/timeout.
     * @param int $length Byte count.
     * @return string Received bytes.
     */
    private function readExact(int $length): string {
        $buffer = '';
        $deadline = microtime(true) + 2.0;
        while (strlen($buffer) < $length) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Frame read deadline exceeded.');
            }
            $chunk = fread($this->stream, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Unexpected socket EOF or read timeout.');
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }

    /**
     * Write a complete short request, or fail if the peer disconnects.
     * @param resource $stream TCP stream.
     * @param string $data Bytes to write.
     * @return void
     */
    private static function writeAll($stream, string $data): void {
        $deadline = microtime(true) + 2.0;
        while ($data !== '') {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Socket write deadline exceeded.');
            }
            $written = fwrite($stream, $data);
            if ($written === false || $written === 0) {
                throw new RuntimeException('Socket write failed.');
            }
            $data = substr($data, $written);
        }
    }
}
