<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Unit;

use InvalidArgumentException;
use Osumi\OsumiFramework\Plugins\OWebsocketJsonAnalyzer;
use Osumi\OsumiFramework\Plugins\OWebsocketJsonAnalysisError;
use Osumi\OsumiFramework\Plugins\OWebsocketJsonType;
use Osumi\OsumiFramework\Plugins\OWebsocketJsonValue;
use PHPUnit\Framework\TestCase;

/** Test the independent original-message analysis without involving the dispatcher. */
final class OWebsocketJsonAnalyzerTest extends TestCase {
    /**
     * Assert that a document produces a complete value.
     * @param string $message Original JSON.
     * @return OWebsocketJsonValue Analyzed value.
     */
    private function value(string $message): OWebsocketJsonValue {
        $value = OWebsocketJsonAnalyzer::analyze($message);
        self::assertInstanceOf(OWebsocketJsonValue::class, $value);
        return $value;
    }

    /**
     * Preserve empty object and empty list as distinct node types.
     * @return void
     */
    public function testEmptyContainersRemainDistinct(): void {
        $object = $this->value('{}');
        $array = $this->value('[]');
        self::assertSame(OWebsocketJsonType::Object, $object->type);
        self::assertSame([], $object->getPropertyNames());
        self::assertNull($object->getItems());
        self::assertSame(OWebsocketJsonType::Array, $array->type);
        self::assertSame([], $array->getItems());
        self::assertNull($array->getPropertyNames());
    }

    /**
     * Preserve nesting, scalar kinds and absence independently of JSON null.
     * @return void
     */
    public function testNestedValuesAndMissingProperties(): void {
        $value = $this->value(" \r\n{\"data\": {\"empty\":{},\"items\":[[],{},null,true,false,\"\",0]}}\t ");
        $data = $value->getProperty('data');
        self::assertSame(['empty', 'items'], $data->getPropertyNames());
        self::assertSame(OWebsocketJsonType::Object, $data->getProperty('empty')->type);
        self::assertNull($data->getProperty('missing'));
        $items = $data->getProperty('items')->getItems();
        self::assertSame([OWebsocketJsonType::Array, OWebsocketJsonType::Object, OWebsocketJsonType::Null,
            OWebsocketJsonType::Boolean, OWebsocketJsonType::Boolean, OWebsocketJsonType::String,
            OWebsocketJsonType::Number], array_map(static fn (OWebsocketJsonValue $v): OWebsocketJsonType => $v->type, $items));
        self::assertTrue($items[3]->getBoolean());
        self::assertFalse($items[4]->getBoolean());
        self::assertSame('', $items[5]->getString());
        self::assertSame('0', $items[6]->getNumber());
        self::assertNull($items[6]->getString());
        self::assertNull($items[5]->getNumber());
        self::assertNull($items[2]->getBoolean());
        self::assertNull($items[5]->getProperty('0'));
    }

    /**
     * Preserve numeric spelling and precision, including values outside PHP and JavaScript ranges.
     * @return void
     */
    public function testScalarRootsAndExactNumberLexemes(): void {
        foreach (['0', '-0', '1.0', '1e+3', '1E-003', '9007199254740993', '9223372036854775808',
            '-9223372036854775809', '1e9999', '1e-9999', '0.12345678901234567890123456789'] as $number) {
            $value = $this->value($number);
            self::assertSame(OWebsocketJsonType::Number, $value->type);
            self::assertSame($number, $value->getNumber());
            self::assertNull($value->getString());
            self::assertSame($number, $this->value('"' . $number . '"')->getString());
        }
        self::assertSame(OWebsocketJsonType::Null, $this->value('null')->type);
        self::assertTrue($this->value('true')->getBoolean());
        self::assertFalse($this->value('false')->getBoolean());
    }

    /**
     * Preserve exact property names even if PHP would coerce numeric keys.
     * @return void
     */
    public function testNamesPreserveNumericAndBinaryStringIdentity(): void {
        $root = $this->value('{"0":1,"-1":2,"01":3,"":4,":0":5,"\\u0000":6,"a\\u0000b":7,"-0":8}');
        self::assertSame(['0', '-1', '01', '', ':0', "\0", "a\0b", '-0'], $root->getPropertyNames());
        foreach ($root->getPropertyNames() as $index => $name) {
            self::assertSame((string) ($index + 1), $root->getProperty($name)->getNumber());
        }
    }

    /**
     * Reject duplicates in objects at any nesting level.
     * @return void
     */
    public function testDuplicateNamesAtEveryLevel(): void {
        foreach (['{"action":"a","action":"b"}', '{"data":{},"data":{}}', '{"x":null,"x":null}',
            '{"data":{"requestId":"a","requestId":"b"}}', '[{"x":1,"x":2}]',
            '{"a":{"b":[{"c":0,"c":1}]}}', '{"":{},"":[]}', '{"0":1,"0":2}'] as $message) {
            self::assertSame(OWebsocketJsonAnalysisError::DuplicateProperty, OWebsocketJsonAnalyzer::analyze($message), $message);
        }
    }

    /**
     * Compare decoded property names, including Unicode escapes and surrogate pairs.
     * @return void
     */
    public function testEscapedEquivalentNamesAreDuplicates(): void {
        foreach (['{"name":1,"\\u006eame":2}', '{"0":1,"\\u0030":2}', '{"é":1,"\\u00e9":2}',
            '{"😀":1,"\\uD83D\\uDE00":2}', '{"/":1,"\\/":2}', '{"\\u0000":1,"\\u0000":2}',
            '{"a\"b":1,"a\\u0022b":2}'] as $message) {
            self::assertSame(OWebsocketJsonAnalysisError::DuplicateProperty, OWebsocketJsonAnalyzer::analyze($message), $message);
        }
    }

    /**
     * Do not normalize case or Unicode, or confuse names from different objects.
     * @return void
     */
    public function testDistinctObjectsAndUnicodeNamesDoNotCollide(): void {
        $root = $this->value('{"name":1,"Name":2,"é":3,"e\\u0301":4,"a":{"name":5},"b":{"name":6}}');
        self::assertSame(['name', 'Name', 'é', "e\u{0301}", 'a', 'b'], $root->getPropertyNames());
        self::assertSame('5', $root->getProperty('a')->getProperty('name')->getNumber());
        self::assertSame('6', $root->getProperty('b')->getProperty('name')->getNumber());
    }

    /**
     * Decode escapes without confusing string contents with structural delimiters.
     * @return void
     */
    public function testStringEscapesAndDelimitersAreDecodedByPhp(): void {
        $original = "quote \" slash / backslash \\ newline \n tab \t \0 😀 { [ , : ] }";
        $json = json_encode(['key' => $original, 'escaped' => '\\u0061', 'tail' => '\\'], JSON_THROW_ON_ERROR);
        $root = $this->value($json);
        self::assertSame($original, $root->getProperty('key')->getString());
        self::assertSame('\\u0061', $root->getProperty('escaped')->getString());
        self::assertSame('\\', $root->getProperty('tail')->getString());
    }

    /**
     * Reject invalid syntax and encodings before inspecting duplicate properties.
     * @return void
     */
    public function testNativeSyntaxAndEncodingErrorsPrecedeDuplicateDetection(): void {
        foreach (['', ' ', '{', '{}{}', '{"x":1,}', '[1,]', '01', '+1', '.1', '1.', '1e', 'NaN', 'Infinity',
            'true false', '"\\x00"', '"\\uD800"', '"\\uDC00"', '"' . "\xFF" . '"', '"' . "\x00" . '"',
            '{"x":1,"x":2,"incomplete":}', "\xEF\xBB\xBF{}"] as $message) {
            self::assertSame(OWebsocketJsonAnalysisError::InvalidJson, OWebsocketJsonAnalyzer::analyze($message));
        }
    }

    /**
     * Match the native PHP depth boundary, including the maximum supported depth.
     * @return void
     */
    public function testDepthMatchesNativeDecoderBoundaries(): void {
        foreach ([3, 64, 512] as $depth) {
            $inside = str_repeat('[', $depth - 1) . '0' . str_repeat(']', $depth - 1);
            $outside = '[' . $inside . ']';
            self::assertTrue(json_validate($inside, $depth));
            self::assertInstanceOf(OWebsocketJsonValue::class, OWebsocketJsonAnalyzer::analyze($inside, $depth));
            self::assertSame(OWebsocketJsonAnalysisError::InvalidJson, OWebsocketJsonAnalyzer::analyze($outside, $depth));
        }
    }

    /**
     * Check original byte length before invoking native validation.
     * @return void
     */
    public function testByteBudgetCountsOriginalBytesBeforeValidation(): void {
        $message = '"é"';
        self::assertSame(4, strlen($message));
        self::assertInstanceOf(OWebsocketJsonValue::class, OWebsocketJsonAnalyzer::analyze($message, 64, 4));
        self::assertSame(OWebsocketJsonAnalysisError::LimitExceeded, OWebsocketJsonAnalyzer::analyze($message, 64, 3));
        self::assertSame(OWebsocketJsonAnalysisError::LimitExceeded, OWebsocketJsonAnalyzer::analyze('not json', 64, 2));
        $boundary = '"' . str_repeat('a', 65534) . '"';
        self::assertInstanceOf(OWebsocketJsonValue::class, OWebsocketJsonAnalyzer::analyze($boundary));
        self::assertSame(OWebsocketJsonAnalysisError::LimitExceeded, OWebsocketJsonAnalyzer::analyze($boundary . ' '));
    }

    /**
     * Limit value allocations, counting containers as well as scalar nodes.
     * @return void
     */
    public function testNodeBudgetIncludesContainersAndScalars(): void {
        $message = '{"a":[null,{},[],true]}'; // 6 nodes, names are not nodes.
        self::assertInstanceOf(OWebsocketJsonValue::class, OWebsocketJsonAnalyzer::analyze($message, 64, 65536, 6));
        self::assertSame(OWebsocketJsonAnalysisError::LimitExceeded, OWebsocketJsonAnalyzer::analyze($message, 64, 65536, 5));
        $wide = '[' . str_repeat('0,', 32766) . '0]';
        self::assertInstanceOf(OWebsocketJsonValue::class, OWebsocketJsonAnalyzer::analyze($wide));
        self::assertSame(OWebsocketJsonAnalysisError::LimitExceeded, OWebsocketJsonAnalyzer::analyze($wide, 64, 65536, 32767));
    }

    /**
     * Reject invalid analysis settings independently of client input.
     * @return void
     */
    public function testInvalidConfigurationIsNotAClientError(): void {
        foreach ([[2, 1, 1], [513, 1, 1], [64, 0, 1], [64, 1, 0], [64, -1, 1]] as [$depth, $bytes, $nodes]) {
            $thrown = false;
            try {
                OWebsocketJsonAnalyzer::analyze('{}', $depth, $bytes, $nodes);
            } catch (InvalidArgumentException) {
                $thrown = true;
            }
            self::assertTrue($thrown);
        }
    }

    /**
     * Keep returned child lists and independent analyses isolated.
     * @return void
     */
    public function testReturnedListsAndFailuresDoNotMutateOtherAnalyses(): void {
        $list = $this->value('[1,2]');
        $copy = $list->getItems();
        $copy[0] = $this->value('3');
        self::assertSame('1', $list->getItems()[0]->getNumber());
        self::assertSame(OWebsocketJsonAnalysisError::DuplicateProperty, OWebsocketJsonAnalyzer::analyze('{"x":1,"x":2}'));
        self::assertSame('3', $this->value('{"x":3}')->getProperty('x')->getNumber());
    }
}
