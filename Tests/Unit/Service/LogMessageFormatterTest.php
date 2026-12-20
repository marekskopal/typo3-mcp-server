<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Service;

use MarekSkopal\MsMcpServer\Service\LogMessageFormatter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LogMessageFormatter::class)]
final class LogMessageFormatterTest extends TestCase
{
    public function testDecodesJsonLogData(): void
    {
        $formatter = new LogMessageFormatter();

        self::assertSame(['tool' => 'pages_update', 'args' => ['uid' => 5]], $formatter->decodeData('{"tool":"pages_update","args":{"uid":5}}'));
    }

    public function testDecodesLegacySerializedLogData(): void
    {
        $formatter = new LogMessageFormatter();

        self::assertSame(['Home', 12], $formatter->decodeData(serialize(['Home', 12])));
    }

    public function testLegacyObjectsBecomeTheirTypeName(): void
    {
        $formatter = new LogMessageFormatter();

        $data = $formatter->decodeData(serialize(['value' => new \ArrayObject([1])]));

        self::assertSame(['value' => '__PHP_Incomplete_Class'], $data);
    }

    public function testReturnsNullForEmptyOrUndecodableLogData(): void
    {
        $formatter = new LogMessageFormatter();

        self::assertNull($formatter->decodeData(''));
        self::assertNull($formatter->decodeData(null));
        self::assertNull($formatter->decodeData('not json'));
        self::assertNull($formatter->decodeData('"a scalar"'));
    }

    public function testSubstitutesPercentPlaceholders(): void
    {
        $formatter = new LogMessageFormatter();

        self::assertSame(
            'Record "Home" (pages:1) was updated',
            $formatter->format('Record "%s" (%s) was updated', ['Home', 'pages:1']),
        );
    }

    public function testSubstitutesNamedPlaceholders(): void
    {
        $formatter = new LogMessageFormatter();

        self::assertSame(
            'Login from 10.0.0.1 failed',
            $formatter->format('Login from {ip} failed', ['ip' => '10.0.0.1']),
        );
    }

    public function testIgnoresNestedValuesAsSubstitutes(): void
    {
        $formatter = new LogMessageFormatter();

        self::assertSame(
            'Tool {args} ran',
            $formatter->format('Tool {args} ran', ['args' => ['uid' => 5]]),
        );
    }

    public function testKeepsDetailsWhenPlaceholderCountDoesNotMatch(): void
    {
        $formatter = new LogMessageFormatter();

        self::assertSame('Moved  to ', $formatter->format('Moved %s to %s', []));
        self::assertSame('MCP tool pages_list failed (3ms)', $formatter->format('MCP tool pages_list failed (3ms)', null));
    }

    public function testInterpolatesPsr3PlaceholdersWithoutSprintf(): void
    {
        $formatter = new LogMessageFormatter();

        self::assertSame(
            'Core: Exception handler (WEB): 50% of {missing} in a.b',
            $formatter->interpolate('Core: Exception handler ({mode}): 50% of {missing} in {file.name}', ['mode' => 'WEB', 'file.name' => 'a.b', 'missing' => ['x']]),
        );
        self::assertSame('no data {x}', $formatter->interpolate('no data {x}', null));
    }
}
