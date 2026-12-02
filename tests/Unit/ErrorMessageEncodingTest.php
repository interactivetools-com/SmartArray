<?php
declare(strict_types=1);

namespace Itools\SmartArray\Tests\Unit;

use Itools\SmartArray\SmartArrayBase;
use Itools\SmartArray\Tests\Support\SmartArrayTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * Exception, warning and deprecation messages are plain text: a key, field or
 * method name from the caller appears in the message byte for byte, and whatever
 * prints the message encodes it. The two copies the library prints itself, the
 * missing-key warning and the 'notify' deprecation notice, HTML-encode the value.
 *
 * PlainMessagesTest in tests/Integration checks the source for the same rule.
 */
class ErrorMessageEncodingTest extends SmartArrayTestCase
{
    /** Every character h() changes */
    private const PAYLOAD = '<b>O\'Brien & "co"</b>';

    /** PAYLOAD as the printed copies show it */
    private const PAYLOAD_HTML = '&lt;b&gt;O&apos;Brien &amp; &quot;co&quot;&lt;/b&gt;';

    //region Exceptions

    /**
     * Each case runs one throw site with PAYLOAD as the caller's value.
     *
     * @return array<string, array{class-string<SmartArrayBase>, callable}>
     */
    public static function throwSiteProvider(): array
    {
        $sites = [
            'setElement key'        => fn($class) => $class::new([])->{self::PAYLOAD} = new stdClass(),
            '__call method'         => fn($class) => $class::new([])->{self::PAYLOAD}(),
            '__callStatic method'   => fn($class) => $class::{self::PAYLOAD}(),
            'where() list hint'     => fn($class) => $class::new([['a' => 1]])->where([self::PAYLOAD]),
            'indexBy float field'   => fn($class) => $class::new([[self::PAYLOAD => 1.5]])->indexBy(self::PAYLOAD),
            'groupBy float field'   => fn($class) => $class::new([[self::PAYLOAD => 1.5]])->groupBy(self::PAYLOAD),
            'column float indexKey' => fn($class) => $class::new([['a' => 1, self::PAYLOAD => 1.5]])->column('a', self::PAYLOAD),
            'load() field name'     => fn($class) => $class::new(['id' => 1], ['loadHandler' => fn() => [[], []]])->load(self::PAYLOAD),
            'jsonSerialize key'     => fn($class) => $class::new([self::PAYLOAD . "\xE9" => 1, self::PAYLOAD . "\xC0" => 2])->jsonSerialize(),
            'orThrow() text'        => fn($class) => $class::new([])->orThrow(self::PAYLOAD),
        ];

        $cases = [];
        foreach (self::modeProvider() as $mode => [$class]) {
            foreach ($sites as $site => $trigger) {
                $cases["$mode: $site"] = [$class, $trigger];
            }
        }
        return $cases;
    }

    #[DataProvider('throwSiteProvider')]
    public function testExceptionMessagesShowTheValueAsIs(string $class, callable $trigger): void
    {
        $thrown = self::thrownBy(fn() => $trigger($class));

        $this->assertNotNull($thrown, 'expected a throw');
        $this->assertStringContainsString(self::PAYLOAD, $thrown->getMessage());
    }

    //endregion
    //region Deprecation notices

    #[DataProvider('modeProvider')]
    public function testWhereArrayNoticeShowsFieldAndValueAsIs(string $class): void
    {
        $rows = $class::new([[self::PAYLOAD => 'x']]);

        [, $notices] = $this->captureDeprecations(fn() => $rows->where([self::PAYLOAD => self::PAYLOAD]));

        $this->assertCount(1, $notices);
        $this->assertStringContainsString("->where('" . self::PAYLOAD . "', '" . self::PAYLOAD . "')", $notices[0]);
    }

    #[DataProvider('modeProvider')]
    public function testBracketNoticeEncodesOnlyThePrintedCopy(string $class): void
    {
        $this->assertSame('notify', SmartArrayBase::$onOffsetAccess, 'precondition: default mode');
        $sa = $class::new([self::PAYLOAD => 'x']);

        [[, $output], $notices] = $this->captureDeprecations(fn() => $this->captureOutput(fn() => $sa[self::PAYLOAD]));

        $this->assertStringContainsString("Replace ['" . self::PAYLOAD_HTML . "'] with ->{'" . self::PAYLOAD_HTML . "'}", $output);
        $this->assertStringNotContainsString(self::PAYLOAD, $output);
        $this->assertCount(1, $notices);
        $this->assertStringContainsString("Replace ['" . self::PAYLOAD . "'] with ->{'" . self::PAYLOAD . "'}", $notices[0]);
    }

    #[DataProvider('modeProvider')]
    public function testBracketNoticeInThrowModeShowsTheKeyAsIs(string $class): void
    {
        $sa       = $class::new([self::PAYLOAD => 'x']);
        $original = SmartArrayBase::$onOffsetAccess;

        SmartArrayBase::$onOffsetAccess = 'throw';
        try {
            $thrown = self::thrownBy(fn() => $sa[self::PAYLOAD]);
        } finally {
            SmartArrayBase::$onOffsetAccess = $original;
        }

        $this->assertInstanceOf(RuntimeException::class, $thrown);
        $this->assertStringContainsString("Replace ['" . self::PAYLOAD . "'] with ->{'" . self::PAYLOAD . "'}", $thrown->getMessage());
    }

    //endregion
    //region Missing-key warnings

    #[DataProvider('modeProvider')]
    public function testMissingKeyWarningEncodesOnlyTheEchoedCopy(string $class): void
    {
        $row = $class::new([['name' => 'Bob']])->first();  // only result-set rows warn

        [[, $output], $warnings] = $this->captureErrors(fn() => $this->captureOutput(fn() => $row->{self::PAYLOAD}), E_USER_WARNING);

        $this->assertStringContainsString(self::PAYLOAD_HTML . ' is undefined in ', $output);
        $this->assertStringNotContainsString(self::PAYLOAD, $output);
        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith(self::PAYLOAD . ' is undefined in ', $warnings[0]);
    }

    #[DataProvider('modeProvider')]
    public function testMissingFieldWarningEncodesOnlyTheEchoedCopy(string $class): void
    {
        $rows = $class::new([['name' => 'Bob']]);

        [[, $output], $warnings] = $this->captureErrors(fn() => $this->captureOutput(fn() => $rows->sortBy(self::PAYLOAD)), E_USER_WARNING);

        $this->assertStringContainsString("sortBy(): `" . self::PAYLOAD_HTML . "` doesn't exist", $output);
        $this->assertStringNotContainsString(self::PAYLOAD, $output);
        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith("sortBy(): `" . self::PAYLOAD . "` doesn't exist", $warnings[0]);
    }

    //endregion
    //region Helpers

    /**
     * Runs $fn and returns what it threw, or null if it returned. Used instead of
     * try/catch + fail() because PHPUnit's own failure exceptions extend RuntimeException.
     */
    private static function thrownBy(callable $fn): ?Throwable
    {
        try {
            $fn();
        } catch (Throwable $e) {
            return $e;
        }
        return null;
    }

    //endregion
}
