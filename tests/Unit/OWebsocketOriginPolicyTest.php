<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use InvalidArgumentException;
use Osumi\OsumiFramework\Plugins\OWebsocketOriginPolicy as Policy;
use PHPUnit\Framework\TestCase;

/** Regression coverage of the exact Origin policy without transport dependencies. */
final class OWebsocketOriginPolicyTest extends TestCase {
    /**
     * Missing or empty configuration denies browser and non-browser origins.
     * @return void
     */
    public function testDefaultsDenyAllOrigins(): void {
        foreach ([[], ['allowed_origins' => []]] as $config) {
            $policy = Policy::fromConfig($config);
            self::assertFalse($policy->allows([]));
            self::assertFalse($policy->allows(['http://localhost']));
        }
    }

    /**
     * Scheme, host and effective port must all match.
     * @return void
     */
    public function testFullOriginMustMatch(): void {
        $policy = Policy::fromConfig(['allowed_origins' => ['https://void.example.test:8443', 'http://localhost:4200']]);
        self::assertTrue($policy->allows(['https://void.example.test:8443']));
        self::assertTrue($policy->allows(['http://localhost:4200']));
        foreach (['http://void.example.test:8443', 'https://void.example.test', 'https://void.example.test:8444',
            'https://sub.void.example.test:8443', 'https://void.example.test.evil:8443', 'http://localhost:4201'] as $origin) {
            self::assertFalse($policy->allows([$origin]), $origin);
        }
    }

    /**
     * Equivalent host case, default ports and IPv6 spellings compare consistently.
     * @return void
     */
    public function testCanonicalOriginComparison(): void {
        $policy = Policy::fromConfig(['allowed_origins' => ['HTTPS://Example.Test:443', 'http://localhost',
            'http://127.0.0.1:8080', 'https://[2001:0db8:0:0:0:0:0:1]', 'https://xn--bcher-kva.example']]);
        foreach (['https://example.test', 'HTTP://LOCALHOST:80', 'http://127.0.0.1:8080',
            'https://[2001:db8::1]:443', 'https://xn--bcher-kva.example'] as $origin) {
            self::assertTrue($policy->allows([$origin]), $origin);
        }
        self::assertFalse($policy->allows(['https://[2001:db8::2]']));
    }

    /**
     * Invalid, opaque and ambiguous header values are rejected even with wildcard.
     * @return void
     */
    public function testWildcardOnlyAllowsWellFormedSingleHttpOrigin(): void {
        $policy = Policy::fromConfig(['allowed_origins' => ['*']]);
        self::assertTrue($policy->allows(['https://other.example.test']));
        foreach ([[], [''], ['null'], ['*'], ['https://a.test', 'https://a.test'], ['https://a.test, https://b.test'],
            ['https://a.test https://b.test'], ['https://a.test/'], ['https://a.test?x=1'], ['https://a.test#x'],
            ['https://user@a.test'], ['ws://a.test'], ['file://a.test'], ['https://a.test:0'], ['https://a.test:65536'],
            ['https://a.test:'], ['https://a..test'], ['https://-a.test'], ['https://a.test.'], ['https://[bad]'],
            ['https://999.999.999.999'], [' https://a.test'], ["https://a.test\n"]] as $headers) {
            self::assertFalse($policy->allows($headers), json_encode($headers));
        }
    }

    /**
     * Missing and present-but-invalid headers use separate decisions.
     * @return void
     */
    public function testMissingOriginIsAnIndependentOption(): void {
        $policy = Policy::fromConfig(['allow_missing_origin' => true]);
        self::assertTrue($policy->allows([]));
        self::assertFalse($policy->allows(['']));
        self::assertFalse($policy->allows(['null']));
        self::assertFalse($policy->allows(['https://other.example.test']));
        $wildcard = Policy::fromConfig(['allowed_origins' => ['*'], 'allow_missing_origin' => true]);
        self::assertTrue($wildcard->allows([]));
        self::assertTrue($wildcard->allows(['http://localhost']));
        self::assertFalse($wildcard->allows(['null']));
    }

    /**
     * Reject ambiguous or invalid configuration before starting the server.
     * @return void
     */
    public function testInvalidConfigurationIsRejected(): void {
        foreach ([['allowed_origins' => null], ['allowed_origins' => '*'], ['allowed_origins' => ['x' => 'https://a.test']],
            ['allowed_origins' => [1]], ['allowed_origins' => ['*', 'https://a.test']], ['allowed_origins' => ['*', '*']],
            ['allowed_origins' => ['https://*.test']], ['allowed_origins' => ['https://a.test/']], ['allowed_origins' => ['null']],
            ['allow_missing_origin' => 'true'], ['allow_missing_origin' => null], ['allow_missing_origin' => 1]] as $config) {
            try {
                Policy::fromConfig($config);
                self::fail('Accepted invalid configuration: ' . json_encode($config));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('WebSocket', $e->getMessage());
            }
        }
    }
}
