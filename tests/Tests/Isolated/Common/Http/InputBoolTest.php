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

use OpenEMR\Common\Http\InputBool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
final class InputBoolTest extends TestCase
{
    /**
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     *
     * @return iterable<string, array{mixed, ?bool}>
     */
    public static function valueProvider(): iterable
    {
        yield 'true word' => ['true', true];
        yield 'one' => ['1', true];
        yield 'on' => ['on', true];
        yield 'yes in capitals' => ['YES', true];
        yield 'false word' => ['false', false];
        yield 'zero' => ['0', false];
        yield 'off' => ['off', false];
        yield 'empty string' => ['', false];
        yield 'surrounding whitespace' => [' true ', true];
        yield 'other word' => ['maybe', null];
        yield 'two' => ['2', null];
        yield 'array' => [['true'], null];
    }

    #[DataProvider('valueProvider')]
    public function testAFieldValue(mixed $value, ?bool $expected): void
    {
        $this->assertSame($expected, InputBool::of(Request::create('/', 'POST', ['field' => $value])->request, 'field'));
    }

    public function testAnAbsentField(): void
    {
        $this->assertNull(InputBool::of(Request::create('/', 'POST')->request, 'field'));
    }
}
