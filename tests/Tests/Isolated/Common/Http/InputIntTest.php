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

use OpenEMR\Common\Http\InputInt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
final class InputIntTest extends TestCase
{
    /**
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     *
     * @return iterable<string, array{mixed, ?int}>
     */
    public static function valueProvider(): iterable
    {
        yield 'positive' => ['42', 42];
        yield 'zero' => ['0', 0];
        yield 'negative' => ['-7', -7];
        yield 'plus sign' => ['+7', 7];
        yield 'surrounding whitespace' => [' 12 ', 12];
        yield 'leading zero' => ['012', null];
        yield 'decimal' => ['1.5', null];
        yield 'word' => ['abc', null];
        yield 'empty string' => ['', null];
        yield 'past PHP_INT_MAX' => ['99999999999999999999', null];
        yield 'array' => [['1'], null];
    }

    #[DataProvider('valueProvider')]
    public function testAFieldValue(mixed $value, ?int $expected): void
    {
        $this->assertSame($expected, InputInt::of(Request::create('/', 'POST', ['field' => $value])->request, 'field'));
    }

    public function testAnAbsentField(): void
    {
        $this->assertNull(InputInt::of(Request::create('/', 'POST', [])->request, 'field'));
    }

    public function testListOfKeepsIntegerEntriesInOrder(): void
    {
        $bag = Request::create('/', 'POST', ['field' => ['1', 'x', '-2', ' 3 ', '012', ['4']]])->request;
        $this->assertSame([1, -2, 3], InputInt::listOf($bag, 'field'));
    }

    public function testListOfAScalarField(): void
    {
        $this->assertSame([], InputInt::listOf(Request::create('/', 'POST', ['field' => '1'])->request, 'field'));
    }

    public function testListOfAnAbsentField(): void
    {
        $this->assertSame([], InputInt::listOf(Request::create('/', 'POST', [])->request, 'field'));
    }
}
