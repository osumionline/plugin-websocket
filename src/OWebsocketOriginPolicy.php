<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use InvalidArgumentException;

/** @internal Exact HTTP(S) Origin policy for the WebSocket upgrade. */
final readonly class OWebsocketOriginPolicy {
    /**
     * Store the normalized allowlist for one server run.
     * @param array<string, true> $origins Canonical allowed origins.
     * @param bool $wildcard Whether every well-formed HTTP(S) origin is allowed.
     * @param bool $allow_missing Whether a request without Origin is allowed.
     * @return void
     */
    private function __construct(private array $origins, private bool $wildcard, private bool $allow_missing) {}

    /**
     * Parse the policy before binding a socket. Defaults deny every origin.
     * @param array<string, mixed> $config Plugin configuration.
     * @throws InvalidArgumentException If a policy option is malformed.
     * @return self Validated policy for the next server run.
     */
    public static function fromConfig(array $config): self {
        $entries = array_key_exists('allowed_origins', $config) ? $config['allowed_origins'] : [];
        $allow_missing = array_key_exists('allow_missing_origin', $config) ? $config['allow_missing_origin'] : false;
        if (!is_array($entries) || !array_is_list($entries)) {
            throw new InvalidArgumentException('WebSocket allowed_origins must be a list of HTTP(S) origins.');
        }
        if (!is_bool($allow_missing)) {
            throw new InvalidArgumentException('WebSocket allow_missing_origin must be a boolean.');
        }
        if ($entries === ['*']) {
            return new self([], true, $allow_missing);
        }
        $origins = [];
        foreach ($entries as $entry) {
            $origin = is_string($entry) ? self::normalize($entry) : null;
            if ($origin === null) {
                throw new InvalidArgumentException('WebSocket allowed_origins contains an invalid origin; wildcard must be the sole entry.');
            }
            $origins[$origin] = true;
        }
        return new self($origins, false, $allow_missing);
    }

    /**
     * Evaluate the parsed Origin header values without trusting proxy headers.
     * Missing, empty, opaque, malformed and multiple origins are distinct cases.
     * @param list<string> $headers Values returned by the HTTP request parser.
     * @return bool Whether the upgrade is allowed by this policy.
     */
    public function allows(array $headers): bool {
        if ($headers === []) {
            return $this->allow_missing;
        }
        if (count($headers) !== 1 || !isset($headers[0]) || !is_string($headers[0])) {
            return false;
        }
        $origin = self::normalize($headers[0]);
        return $origin !== null && ($this->wildcard || isset($this->origins[$origin]));
    }

    /**
     * Normalize a single serialized HTTP(S) origin: scheme, host, effective port.
     * Reject URLs with paths, credentials, query, fragments or wildcard subdomains.
     * Internationalized names must be supplied in their ASCII (punycode) form.
     * @param string $value Origin string from configuration or parsed HTTP header.
     * @return string|null Canonical origin or null if unsupported or malformed.
     */
    private static function normalize(string $value): ?string {
        if (!preg_match('/\A(https?):\/\/(\[[0-9a-f:.]+\]|[a-z0-9.-]+)(?::([0-9]{1,5}))?\z/iD', $value, $parts)) {
            return null;
        }
        $scheme = strtolower($parts[1]);
        $host = strtolower($parts[2]);
        if (str_starts_with($host, '[')) {
            $ip = substr($host, 1, -1);
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }
            $host = '[' . inet_ntop(inet_pton($ip)) . ']';
        } elseif (strlen($host) > 253 || str_ends_with($host, '.') ||
            filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false ||
            (preg_match('/\A[0-9.]+\z/', $host) && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false)) {
            return null;
        }
        $port = isset($parts[3]) ? (int) $parts[3] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            return null;
        }
        return $scheme . '://' . $host . ':' . $port;
    }
}
