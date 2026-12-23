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

use OpenEMR\Common\Http\InputFloat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
final class InputFloatTest extends TestCase
{
    /**
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     *
     * @return iterable<string, array{mixed, ?float}>
     */
    public static function valueProvider(): iterable
    {
        yield 'decimal' => ['12.50', 12.5];
        yield 'integer' => ['42', 42.0];
        yield 'zero' => ['0', 0.0];
        yield 'negative' => ['-7.25', -7.25];
        yield 'exponent' => ['1e3', 1000.0];
        yield 'surrounding whitespace' => [' 3.5 ', 3.5];
        yield 'thousands separator' => ['1,000', null];
        yield 'word' => ['abc', null];
        yield 'empty string' => ['', null];
        yield 'array' => [['1.5'], null];
    }

    #[DataProvider('valueProvider')]
    public function testAFieldValue(mixed $value, ?float $expected): void
    {
        $this->assertSame($expected, InputFloat::of(Request::create('/', 'POST', ['field' => $value])->request, 'field'));
    }

    public function testAnAbsentField(): void
    {
        $this->assertNull(InputFloat::of(Request::create('/', 'POST')->request, 'field'));
    }
}
