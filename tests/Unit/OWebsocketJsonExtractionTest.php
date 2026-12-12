<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use Osumi\OsumiFramework\Plugins\OWebsocketJsonAnalyzer;
use Osumi\OsumiFramework\Plugins\OWebsocketJsonAnalysisError;
use PHPUnit\Framework\TestCase;

/** The extraction-only traversal must retain the full analyzer's rejection guarantees. */
final class OWebsocketJsonExtractionTest extends TestCase {
    /**
     * Match escaped object names and decoded strings without traversing arrays.
     * @return void
     */
    public function testExactPathAndScalarTypes(): void {
        self::assertSame('A-1', OWebsocketJsonAnalyzer::extractString('{"\u0064ata":{"requestId":"\u0041-1"}}', ['data','requestId']));
        foreach (['{"data":[{"requestId":"a"}]}', '{"data":{"requestId":1}}', '{"data":{"requestId":true}}',
            '{"data":{"requestId":null}}', '{"data":{"requestId":{}}}', '{"data":{"requestId":["a"]}}', '"a"'] as $json) {
            self::assertNull(OWebsocketJsonAnalyzer::extractString($json, ['data','requestId']));
        }
    }

    /**
     * A later duplicate or malformed suffix invalidates the entire result.
     * @return void
     */
    public function testNoPartialResult(): void {
        foreach (['{"id":"a","nested":[{"name":1,"\u006eame":2}]}', '{"id":"a","id":"b"}', '{"id":"a","x":1,"x":2}'] as $json) {
            self::assertSame(OWebsocketJsonAnalysisError::DuplicateProperty, OWebsocketJsonAnalyzer::extractString($json, ['id']));
        }
        self::assertSame(OWebsocketJsonAnalysisError::InvalidJson, OWebsocketJsonAnalyzer::extractString('{"id":"a",', ['id']));
    }

    /**
     * Apply the same node, byte, depth and syntax limits as full analysis.
     * @return void
     */
    public function testBudgetsAndDepth(): void {
        $json = '{"id":"a","values":[0,1,2]}';
        self::assertSame('a', OWebsocketJsonAnalyzer::extractString($json, ['id'], 3, strlen($json), 6));
        self::assertSame(OWebsocketJsonAnalysisError::LimitExceeded, OWebsocketJsonAnalyzer::extractString($json, ['id'], 3, strlen($json)-1, 6));
        self::assertSame(OWebsocketJsonAnalysisError::LimitExceeded, OWebsocketJsonAnalyzer::extractString($json, ['id'], 3, strlen($json), 5));
        self::assertSame(OWebsocketJsonAnalysisError::InvalidJson, OWebsocketJsonAnalyzer::extractString('{"id":"a","values":[[]]}', ['id'], 3));
    }
}
