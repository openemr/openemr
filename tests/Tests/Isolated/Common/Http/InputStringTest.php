<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http;

use OpenEMR\Common\Http\InputString;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
final class InputStringTest extends TestCase
{
    public function testAStringField(): void
    {
        $this->assertSame('value', InputString::of(Request::create('/', 'POST', ['field' => 'value'])->request, 'field'));
    }

    public function testAnEmptyStringField(): void
    {
        $this->assertSame('', InputString::of(Request::create('/', 'POST', ['field' => ''])->request, 'field'));
    }

    public function testAnAbsentField(): void
    {
        $this->assertNull(InputString::of(Request::create('/', 'POST', [])->request, 'field'));
    }

    public function testAnArrayFieldDoesNotThrow(): void
    {
        $this->assertNull(InputString::of(Request::create('/', 'POST', ['field' => ['value']])->request, 'field'));
    }

    public function testAllOfReadsOnlyTheNamedFields(): void
    {
        $bag = Request::create('/', 'POST', ['text' => 'value', 'empty' => '', 'array' => ['value'], 'other' => 'x'])->request;
        $keys = ['text', 'empty', 'array', 'absent'];

        $this->assertSame(
            ['text' => 'value', 'empty' => '', 'array' => null, 'absent' => null],
            InputString::allOf($bag, $keys)
        );
        $this->assertSame(
            ['text' => 'value', 'empty' => '', 'array' => 'none', 'absent' => 'none'],
            InputString::allOf($bag, $keys, 'none')
        );
    }

    /**
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     *
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function numberCharsProvider(): iterable
    {
        yield 'dashed date' => ['2026-12-22', '2026-12-22'];
        yield 'slashed date' => ['2026/12/22', '20261222'];
        yield 'signs' => ['+12-3', '+12-3'];
        yield 'letters and spaces' => [' 1a 2b ', '12'];
        yield 'decimal point' => ['1.5', '15'];
        yield 'no number characters' => ['abc', ''];
        yield 'empty string' => ['', ''];
        yield 'array' => [['2026-12-22'], null];
    }

    #[DataProvider('numberCharsProvider')]
    public function testNumberCharsOf(mixed $value, ?string $expected): void
    {
        $this->assertSame($expected, InputString::numberCharsOf(Request::create('/', 'GET', ['field' => $value])->query, 'field'));
    }

    /**
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     *
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function blankProvider(): iterable
    {
        yield 'absent' => [[], true];
        yield 'empty string' => [['field' => ''], true];
        yield 'zero' => [['field' => '0'], true];
        yield 'empty array' => [['field' => []], true];
        yield 'zero with a decimal' => [['field' => '0.0'], false];
        yield 'space' => [['field' => ' '], false];
        yield 'text' => [['field' => 'value'], false];
        yield 'array' => [['field' => ['']], false];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('blankProvider')]
    public function testIsBlank(array $fields, bool $expected): void
    {
        $this->assertSame($expected, InputString::isBlank(Request::create('/', 'POST', $fields)->request, 'field'));
    }

    public function testNumberCharsOfAnAbsentField(): void
    {
        $this->assertNull(InputString::numberCharsOf(Request::create('/', 'GET')->query, 'field'));
    }
}
