<?php

/**
 * The employer lock id accepts a whole patient id that arrived as a float or as text.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use OpenEMR\Services\EmployerLockId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EmployerLockIdTest extends TestCase
{
    /**
     * @return array<string, array{mixed, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function lockIdProvider(): array
    {
        return [
            'int' => [42, 42],
            'float whole' => [42.0, 42],
            'digits' => ['42', 42],
            'leading plus' => ['+42', 42],
            'leading plus and a zero fraction' => ['+42.0', 42],
            'leading plus and a fraction' => ['+42.5', 42],
            'two plus signs' => ['++42', 0],
            'one decimal zero' => ['42.0', 42],
            'two decimal zeros' => ['42.00', 42],
            'padded' => ['00042', 42],
            'zero int' => [0, 0],
            'zero float' => [0.0, 0],
            'fraction' => [42.5, 42],
            'fraction text' => ['42.5', 42],
            'trailing dot' => ['42.', 42],
            'plus trailing dot' => ['+42.', 42],
            'exponent zero' => ['42e0', 42],
            'exponent one' => ['42e1', 42],
            'form feed' => ["\f42", 0],
            'blank' => ['', 0],
            'infinity' => [INF, 0],
            'not a number' => [NAN, 0],
        ];
    }

    #[DataProvider('lockIdProvider')]
    public function testAWholePatientIdTakesTheLock(mixed $pid, int $expected): void
    {
        $this->assertSame($expected, EmployerLockId::from($pid));
    }
}
