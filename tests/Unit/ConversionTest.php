<?php
declare(strict_types=1);

namespace Itools\SmartArray\Tests\Unit;

use InvalidArgumentException;
use RuntimeException;
use Itools\SmartArray\SmartArray;
use Itools\SmartArray\SmartArrayBase;
use Itools\SmartArray\SmartArrayHtml;
use Itools\SmartArray\SmartNull;
use Itools\SmartString\SmartString;
use Itools\SmartArray\Tests\Support\Fixtures;
use Itools\SmartArray\Tests\Support\SmartArrayTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * Conversion out of the object graph: asRaw()/asHtml(), toArray(),
 * getRawValue(), and jsonSerialize()/json_encode().
 *
 * The shared rule across all four: values leave as raw PHP types. Converting
 * modes never encodes anything (encoding happens when a SmartString is output),
 * toArray() and json_encode() hand back the stored values in both modes, and
 * getRawValue() unwraps any Smart* object to its raw equivalent.
 */
class ConversionTest extends SmartArrayTestCase
{
    //region Helpers

    /** The class of the opposite mode: SmartArray <-> SmartArrayHtml. */
    private static function otherMode(string $class): string
    {
        return $class === SmartArray::class ? SmartArrayHtml::class : SmartArray::class;
    }

    /** Convert to the opposite mode, whichever direction that is for $sa. */
    private static function convert(SmartArrayBase $sa): SmartArrayBase
    {
        return $sa instanceof SmartArray ? $sa->asHtml() : $sa->asRaw();
    }

    /**
     * @return array<string, array{string|int|float|bool|null}>
     */
    public static function edgeScalarProvider(): array
    {
        $cases = [];
        foreach (Fixtures::edgeScalars() as $label => $value) {
            $cases[$label] = [$value];
        }
        return $cases;
    }

    //endregion
    //region asRaw() / asHtml(): identity and new instances

    public function testAsRawReturnsSameInstanceWhenAlreadyRaw(): void
    {
        $raw = SmartArray::new(Fixtures::records());

        $this->assertSame($raw, $raw->asRaw(), 'already raw: no copy is made');
    }

    public function testAsHtmlReturnsSameInstanceWhenAlreadyHtml(): void
    {
        $html = SmartArrayHtml::new(Fixtures::records());

        $this->assertSame($html, $html->asHtml(), 'already HTML: no copy is made');
    }

    public function testAsHtmlOnRawReturnsNewInstanceAndLeavesSourceRaw(): void
    {
        $raw = SmartArray::new(['name' => 'Bob']);

        $html = $raw->asHtml();

        $this->assertInstanceOf(SmartArrayHtml::class, $html);
        $this->assertNotSame($raw, $html);
        $this->assertInstanceOf(SmartArray::class, $raw, 'source keeps its own mode');
        $this->assertSame('Bob', $raw->name, 'source still returns raw values');
        $this->assertInstanceOf(SmartString::class, $html->name, 'result returns SmartStrings');
    }

    public function testAsRawOnHtmlReturnsNewInstanceAndLeavesSourceHtml(): void
    {
        $html = SmartArrayHtml::new(['name' => 'Bob']);

        $raw = $html->asRaw();

        $this->assertInstanceOf(SmartArray::class, $raw);
        $this->assertNotSame($html, $raw);
        $this->assertInstanceOf(SmartArrayHtml::class, $html, 'source keeps its own mode');
        $this->assertInstanceOf(SmartString::class, $html->name, 'source still returns SmartStrings');
        $this->assertSame('Bob', $raw->name, 'result returns raw values');
    }

    #[DataProvider('modeProvider')]
    public function testConversionPreservesDataExactly(string $class): void
    {
        $sa = $class::new(Fixtures::records());

        $converted = self::convert($sa);

        $this->assertInstanceOf(self::otherMode($class), $converted);
        $this->assertSame(Fixtures::records(), $converted->toArray(), 'values cross unchanged, nothing encoded');
        $this->assertSame(Fixtures::records(), $sa->toArray(), 'source unchanged');
    }

    #[DataProvider('modeProvider')]
    public function testRoundTripConversionReturnsToStartingMode(string $class): void
    {
        $sa = $class::new(Fixtures::records());

        $roundTripped = self::convert(self::convert($sa));

        $this->assertInstanceOf($class, $roundTripped);
        $this->assertNotSame($sa, $roundTripped, 'each direction builds a new object');
        $this->assertSame(Fixtures::records(), $roundTripped->toArray());
    }

    #[DataProvider('modeProvider')]
    public function testConversionRebuildsChildRowsInTheNewMode(string $class): void
    {
        $sa = $class::new([['html' => '<b>x</b>']]);

        $converted  = self::convert($sa);
        $otherClass = self::otherMode($class);

        $this->assertInstanceOf($otherClass, $converted->first(), 'rows take the new mode, not the source mode');
        $this->assertModeValue('<b>x</b>', $converted->first()->html, $otherClass, 'and so do their values');
    }

    #[DataProvider('modeProvider')]
    public function testConversionCopiesRowsSoWritesDoNotAffectSource(string $class): void
    {
        $sa = $class::new([['a' => 1], ['a' => 2]]);

        $converted = self::convert($sa);
        $converted->first()->a = 99;
        $converted->extra      = 'added';

        $this->assertSame([['a' => 1], ['a' => 2]], $sa->toArray(), 'source rows are copies, not shared objects');
        $this->assertSame([['a' => 99], ['a' => 2], 'extra' => 'added'], $converted->toArray());
    }

    #[DataProvider('modeProvider')]
    public function testConversionOfEmptyArrayGivesEmptyArrayOfOtherMode(string $class): void
    {
        $converted = self::convert($class::new([]));

        $this->assertInstanceOf(self::otherMode($class), $converted);
        $this->assertSame([], $converted->toArray());
        $this->assertSame(0, $converted->count());
    }

    #[DataProvider('modeProvider')]
    public function testConversionEmitsNoOutputOrDeprecations(string $class): void
    {
        $sa = $class::new(Fixtures::records());

        [[, $output], $deprecations] = $this->captureDeprecations(
            fn() => $this->captureOutput(fn() => [$sa->asRaw(), $sa->asHtml()]),
        );

        $this->assertSame('', $output);
        $this->assertSame([], $deprecations);
    }

    //endregion
    //region asRaw() / asHtml(): metadata

    #[DataProvider('modeProvider')]
    public function testConversionPreservesMysqliMetadata(string $class): void
    {
        $metadata = ['affected_rows' => 5, 'insert_id' => 42];
        $sa       = $class::new([['id' => 1], ['id' => 2]], ['mysqli' => $metadata]);

        $converted = self::convert($sa);

        $this->assertSame($metadata, $converted->mysqli());
        $this->assertSame(42, $converted->mysqli('insert_id'));
        $this->assertSame($metadata, $converted->first()->mysqli(), 'rows of the converted array carry it too');
    }

    #[DataProvider('modeProvider')]
    public function testConversionPreservesLoadHandler(string $class): void
    {
        // The handler is not readable from outside, so a working load() call is the observable proof
        $handler = fn(SmartArrayBase $row, string $field) => [[['loaded' => $field]], ['insert_id' => 9]];
        $sa      = $class::new(['id' => 1], ['loadHandler' => $handler]);

        $loaded = self::convert($sa)->load('orders');

        $this->assertInstanceOf(self::otherMode($class), $loaded, 'loaded data takes the converted array\'s mode');
        $this->assertSame([['loaded' => 'orders']], $loaded->toArray());
        $this->assertSame(['insert_id' => 9], $loaded->mysqli(), 'handler metadata replaces the source metadata');
    }

    #[DataProvider('modeProvider')]
    public function testConversionKeepsTheSourceAsRootEvenThoughItIsTheOtherMode(string $class): void
    {
        // Conversion keeps the source's root pointer, same as where()/filter()/map().
        // root() is @internal and its consumers only read metadata, which is
        // mode-independent, so root() being the other mode is fine. This is also why
        // assertValidStructure() cannot run on a converted nested array: it
        // requires every descendant to share the root's class.
        $sa = $class::new(Fixtures::records());

        $converted = self::convert($sa);

        $this->assertSame($sa, $converted->root(), 'root points at the source object');
        $this->assertInstanceOf($class, $converted->root(), 'so root() is the mode we converted away from');
        $this->assertSame($sa, $converted->first()->root(), 'rows of the converted array point there too');
    }

    #[DataProvider('modeProvider')]
    public function testConversionKeepsRowPositionMetadata(string $class): void
    {
        // asRaw()/asHtml() return the same row in a different mode, not a new
        // derived array, so it keeps its place in the result set.
        $rows = $class::new([['a' => 1], ['a' => 2]]);
        $row  = $rows->last();

        $this->assertSame(2, $row->position(), 'precondition: the row knows its position');
        $this->assertTrue($row->isLast());

        $converted = self::convert($row);

        $this->assertSame(2, $converted->position());
        $this->assertFalse($converted->isFirst());
        $this->assertTrue($converted->isLast());
    }

    //endregion
    //region toArray()

    #[DataProvider('modeProvider')]
    public function testToArrayReturnsRawPhpValuesInBothModes(string $class): void
    {
        $sa = $class::new([
            'html'  => '<p>"It\'s"</p>',
            'int'   => 0,
            'float' => 1.23,
            'bool'  => false,
            'null'  => null,
            'empty' => '',
        ]);

        $this->assertSame([
            'html'  => '<p>"It\'s"</p>',
            'int'   => 0,
            'float' => 1.23,
            'bool'  => false,
            'null'  => null,
            'empty' => '',
        ], $sa->toArray(), 'no SmartStrings, no encoding, falsy values intact');
    }

    #[DataProvider('modeProvider')]
    public function testToArrayConvertsNestedRowsToPlainArrays(string $class): void
    {
        $sa = $class::new(['level1' => ['level2' => ['level3' => '<deep>']]]);

        $array = $sa->toArray();

        $this->assertSame(['level1' => ['level2' => ['level3' => '<deep>']]], $array);
        $this->assertIsArray($array['level1'], 'child SmartArrays become plain arrays');
        $this->assertIsArray($array['level1']['level2'], 'all the way down');
    }

    #[DataProvider('modeProvider')]
    public function testToArrayPreservesKeyOrderAndKeyTypes(string $class): void
    {
        $sa = $class::new([
            'zebra'    => 1,
            0          => 2,
            'dash-key' => 3,
            ''         => 4,
            '7'        => 5,
            'apple'    => 6,
        ]);

        $array = $sa->toArray();

        $this->assertSame(['zebra', 0, 'dash-key', '', 7, 'apple'], array_keys($array), 'insertion order kept; numeric string keys are int keys');
        $this->assertSame([1, 2, 3, 4, 5, 6], array_values($array));
    }

    #[DataProvider('modeProvider')]
    public function testToArrayOnEmptyReturnsEmptyArray(string $class): void
    {
        $this->assertSame([], $class::new([])->toArray());
    }

    #[DataProvider('modeProvider')]
    public function testToArrayResultIsIndependentOfInternalStorage(string $class): void
    {
        // Flat arrays hand back internal data directly (copy-on-write), so a
        // caller mutating the result must never reach internal storage
        $sa = $class::new(['name' => 'Amy', 'age' => 30]);

        $array         = $sa->toArray();
        $array['name'] = 'Changed';
        unset($array['age']);

        $this->assertSame(['name' => 'Amy', 'age' => 30], $sa->toArray());
    }

    //endregion
    //region getRawValue()

    public function testGetRawValueUnwrapsSmartStringToItsValue(): void
    {
        $this->assertSame('Hello', SmartArrayBase::getRawValue(new SmartString('Hello')));
        $this->assertSame(42, SmartArrayBase::getRawValue(new SmartString(42)));
        $this->assertNull(SmartArrayBase::getRawValue(new SmartString(null)));
    }

    #[DataProvider('modeProvider')]
    public function testGetRawValueIsCallableOnBothModeClasses(string $class): void
    {
        // Callers reach it through the concrete classes: SmartArray::getRawValue(...)
        $this->assertSame('Hello', $class::getRawValue(new SmartString('Hello')));
    }

    #[DataProvider('modeProvider')]
    public function testGetRawValueUnwrapsSmartArrayToPlainNestedArray(string $class): void
    {
        $sa = $class::new(Fixtures::records());

        $this->assertSame(Fixtures::records(), SmartArrayBase::getRawValue($sa), 'nested rows unwrap too');
        $this->assertSame([], SmartArrayBase::getRawValue($class::new([])));
    }

    #[DataProvider('modeProvider')]
    public function testGetRawValueUnwrapsSmartNullToNull(string $class): void
    {
        $smartNull = $class::new([])->first();

        $this->assertSmartNull($smartNull, 'precondition: first() on an empty array is a SmartNull');
        $this->assertNull(SmartArrayBase::getRawValue($smartNull));
        $this->assertNull(SmartArrayBase::getRawValue(new SmartNull()));
    }

    #[DataProvider('edgeScalarProvider')]
    public function testGetRawValuePassesScalarsAndNullThrough(string|int|float|bool|null $value): void
    {
        $this->assertSame($value, SmartArrayBase::getRawValue($value));
    }

    public function testGetRawValueUnwrapsSmartValuesInsidePlainArraysRecursively(): void
    {
        $input = [
            'plain'  => 'text',
            'string' => new SmartString('smart'),
            'row'    => SmartArrayHtml::new(['id' => 1, 'tags' => ['a', 'b']]),
            'nested' => ['deep' => new SmartString('deeper'), 'null' => new SmartNull()],
        ];

        $this->assertSame([
            'plain'  => 'text',
            'string' => 'smart',
            'row'    => ['id' => 1, 'tags' => ['a', 'b']],
            'nested' => ['deep' => 'deeper', 'null' => null],
        ], SmartArrayBase::getRawValue($input));
    }

    public function testGetRawValueThrowsOnUnsupportedType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported value type: stdClass');

        SmartArrayBase::getRawValue(new stdClass());
    }

    //endregion
    //region jsonSerialize() and json_encode()

    #[DataProvider('modeProvider')]
    public function testJsonEncodeReturnsUnencodedValuesInBothModes(string $class): void
    {
        // JSON is a data format: SmartArrayHtml's encoding applies to HTML output, not here
        $sa = $class::new(['html' => '<p>"It\'s"</p>', 'int' => 0, 'bool' => false, 'null' => null]);

        $this->assertSame('{"html":"<p>\"It\'s\"<\/p>","int":0,"bool":false,"null":null}', json_encode($sa));
    }

    #[DataProvider('modeProvider')]
    public function testJsonEncodeDescendsIntoNestedRows(string $class): void
    {
        $sa = $class::new(['rows' => [['a' => 1], ['a' => 2]], 'total' => 2]);

        $this->assertSame('{"rows":[{"a":1},{"a":2}],"total":2}', json_encode($sa));
    }

    #[DataProvider('modeProvider')]
    public function testJsonEncodeOnEmptyArrayReturnsEmptyJsonArray(string $class): void
    {
        $this->assertSame('[]', json_encode($class::new([])));
    }

    #[DataProvider('modeProvider')]
    public function testJsonSerializeReturnsChildRowsAsObjects(string $class): void
    {
        // jsonSerialize() hands back the internal data: scalars raw, rows still
        // SmartArrays that json_encode() serializes by calling their own jsonSerialize()
        $sa = $class::new(['rows' => [['a' => 1]], 'total' => 2]);

        $data = $sa->jsonSerialize();

        $this->assertSame(['rows', 'total'], array_keys($data));
        $this->assertInstanceOf($class, $data['rows']);
        $this->assertSame(2, $data['total']);
    }

    #[DataProvider('modeProvider')]
    public function testJsonEncodeSubstitutesMalformedUtf8(string $class): void
    {
        // One corrupt byte used to make json_encode() return false for the whole page
        $flat = $class::new(['name' => "caf\xE9", 'id' => 7]);
        $this->assertSame('{"name":"caf\\ufffd","id":7}', json_encode($flat));

        $nested = $class::new(['rows' => [['title' => "caf\xE9"]]]);
        $this->assertSame('{"rows":[{"title":"caf\\ufffd"}]}', json_encode($nested), 'rows scrub themselves as json_encode descends');
    }

    #[DataProvider('modeProvider')]
    public function testJsonSerializeReplacesMalformedUtf8WithReplacementCharacter(string $class): void
    {
        $sa = $class::new(['name' => "caf\xE9", 'ok' => "caf\u{00E9}"]);

        $data = $sa->jsonSerialize();

        $this->assertSame("caf\u{FFFD}", $data['name'], 'the invalid byte becomes U+FFFD');
        $this->assertSame("caf\u{00E9}", $data['ok'], 'valid UTF-8 is left alone');
        $this->assertSame("caf\xE9", $sa->toArray()['name'], 'the stored value is not modified');
    }

    #[DataProvider('modeProvider')]
    public function testJsonEncodeSubstitutesMalformedUtf8InKeys(string $class): void
    {
        // Keys scrub to U+FFFD like values, so one corrupt byte in a key can't
        // make json_encode() return false and lose the whole document.
        $sa = $class::new(["caf\xE9" => 'value']);

        $this->assertSame('{"caf\\ufffd":"value"}', json_encode($sa));
    }

    #[DataProvider('modeProvider')]
    public function testJsonSerializeReturnsCleanDataUnchanged(string $class): void
    {
        // Clean data (the normal case) skips the rebuild and comes back as-is
        $sa = $class::new(['name' => 'Amy', 'id' => 7, 'note' => "caf\u{00E9}"]);

        $this->assertSame(['name' => 'Amy', 'id' => 7, 'note' => "caf\u{00E9}"], $sa->jsonSerialize());
    }

    #[DataProvider('modeProvider')]
    public function testJsonSerializeKeepsMalformedKeyInPosition(string $class): void
    {
        // Scrubbing a key must not move it to the end of the array
        $sa = $class::new(['a' => 1, "caf\xE9" => 2, 'z' => 3]);

        $this->assertSame(['a', "caf\u{FFFD}", 'z'], array_keys($sa->jsonSerialize()));
    }

    #[DataProvider('modeProvider')]
    public function testJsonSerializeThrowsWhenScrubbedKeysCollide(string $class): void
    {
        // "caf\xE9" and "caf\xC0" both scrub to "caf�" - silently keeping only
        // one record would be data loss, so it throws instead
        $sa = $class::new(["caf\xE9" => 1, "caf\xC0" => 2]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("key `caf\u{FFFD}` appears twice after malformed UTF-8");

        $sa->jsonSerialize();
    }

    #[DataProvider('modeProvider')]
    public function testJsonSerializeThrowsWhenScrubbedKeyMatchesLiteralReplacementChar(string $class): void
    {
        // A malformed key can also collide with a valid key that already spells
        // U+FFFD; both insert orders throw
        $arrays = [
            ["caf\xE9" => 1, "caf\u{FFFD}" => 2],
            ["caf\u{FFFD}" => 1, "caf\xE9" => 2],
        ];
        foreach ($arrays as $array) {
            $thrown = null;
            try {
                $class::new($array)->jsonSerialize();
            } catch (RuntimeException $e) {
                $thrown = $e;
            }
            $this->assertInstanceOf(RuntimeException::class, $thrown, 'collision must throw in both insert orders');
        }
    }

    #[DataProvider('modeProvider')]
    public function testJsonSerializeCollisionMessageNamesTheKey(string $class): void
    {
        // The message is plain text: the key as it is after the substitution
        $sa = $class::new(["<b>\xE9" => 1, "<b>\xC0" => 2]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("jsonSerialize(): key `<b>\u{FFFD}` appears twice");

        $sa->jsonSerialize();
    }

    #[DataProvider('modeProvider')]
    public function testJsonSerializeTurnsInfAndNanIntoNull(string $class): void
    {
        // JSON has no way to write these, and json_encode() returns false for the
        // whole array if it finds one. Only the bad value is lost, not the rest.
        $sa = $class::new(['price' => 1.5, 'inf' => INF, 'negative' => -INF, 'nan' => NAN, 'name' => 'Amy']);

        $this->assertSame('{"price":1.5,"inf":null,"negative":null,"nan":null,"name":"Amy"}', json_encode($sa));
        $this->assertSame(INF, $sa->toArray()['inf'], 'the stored value is not modified');

        $nested = $class::new([['store' => 'A', 'distance' => 2.5], ['store' => 'B', 'distance' => NAN]]);
        $this->assertSame('[{"store":"A","distance":2.5},{"store":"B","distance":null}]', json_encode($nested), 'one bad row keeps the others');
    }

    //endregion
    //region jsonEncode()

    /**
     * Values where a difference in flags or cleanup between the two libraries would show.
     *
     * @return array<string, array{string|int|float|bool|null}>
     */
    public static function jsonParityProvider(): array
    {
        return self::edgeScalarProvider() + [
            'closing script tag'   => ['</script>'],
            'comment and script'   => ['<!--<script>'],
            'ampersand and quotes' => ['a & "b"'],
            'slashes'              => ['a/b\\c'],
            'zero-width space'     => ["a\u{200B}b"],
            'line separator'       => ["a\u{2028}b"],
            'null byte'            => ["a\0b"],
            'numeric string'       => ['007'],
            'largest int'          => [PHP_INT_MAX],
            'long float'           => [0.1 + 0.2],
            'INF'                  => [INF],
            '-INF'                 => [-INF],
            'NAN'                  => [NAN],
        ];
    }

    #[DataProvider('jsonParityProvider')]
    public function testJsonEncodeMethodMatchesSmartString(string|int|float|bool|null $value): void
    {
        $valueJson = SmartString::new($value)->jsonEncode();

        foreach ([SmartArray::class, SmartArrayHtml::class] as $class) {
            $this->assertSame("[$valueJson]", $class::new([$value])->jsonEncode(), "$class flat list");
            $this->assertSame("[{\"x\":$valueJson}]", $class::new([['x' => $value]])->jsonEncode(), "$class nested row");
        }
    }

    #[DataProvider('modeProvider')]
    public function testJsonEncodeMethodIsSafeInsideScriptBlock(string $class): void
    {
        $array = ["</script>'&" => "<!--<script>O'Brien & \"Sons\"</script>", 'city' => 'Montréal'];

        $json = $class::new($array)->jsonEncode();

        $this->assertSame(0, preg_match('/[<>&\']|[^\x20-\x7E]/', $json), "keys and values are plain ASCII with no < > & or ': $json");
        $this->assertSame($array, json_decode($json, true), 'the escapes read back as the original characters');
    }

    #[DataProvider('modeProvider')]
    public function testJsonEncodeMethodKeepsListsAsListsUntilKeysHaveGaps(string $class): void
    {
        $cities = $class::new(['Vancouver', '', 'Ottawa']);

        $this->assertSame('["Vancouver","","Ottawa"]', $cities->jsonEncode());
        $this->assertSame('{"0":"Vancouver","2":"Ottawa"}', $cities->filter()->jsonEncode(), 'key gaps make an object, as with json_encode()');
        $this->assertSame('["Vancouver","Ottawa"]', $cities->filter()->values()->jsonEncode());
        $this->assertSame('[]', $class::new([])->jsonEncode());
    }

    #[DataProvider('modeProvider')]
    public function testJsonEncodeMethodThrowsWhenScrubbedKeysCollide(string $class): void
    {
        $sa = $class::new(["caf\xE9" => 1, "caf\xC0" => 2]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("key `caf\u{FFFD}` appears twice after malformed UTF-8");

        $sa->jsonEncode();
    }

    //endregion
}
