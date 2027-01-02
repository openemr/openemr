<?php

/**
 * The employer lock id is the integer a BIGINT column stores.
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
            'leading plus and a fraction' => ['+42.5', 43],
            'two plus signs' => ['++42', 0],
            'one decimal zero' => ['42.0', 42],
            'two decimal zeros' => ['42.00', 42],
            'padded' => ['00042', 42],
            'zero int' => [0, 0],
            'zero float' => [0.0, 0],
            'fraction' => [42.5, 43],
            'fraction text' => ['42.5', 43],
            'trailing dot' => ['42.', 42],
            'plus trailing dot' => ['+42.', 42],
            'exponent zero' => ['42e0', 42],
            'exponent one' => ['42e1', 420],
            'exponent sixteen' => ['9e+16', 90000000000000000],
            'half up' => ['9.5', 10],
            'under half' => ['9.4', 9],
            'truncated text' => ['9abc', 9],
            'leading dot half' => ['.5', 1],
            'leading dot exponent' => ['.5e2', 50],
            'padded exponent' => ['42e0000001', 420],
            'clamped exponent' => ['9e+19', PHP_INT_MAX],
            'fraction times a large exponent' => ['0.5e19', 5000000000000000000],
            'leading dot times a large exponent' => ['.5e19', 5000000000000000000],
            'small fraction times a larger exponent' => ['0.0000000000000000042e20', 420],
            'long integer times a negative exponent' => ['420000000000000000000e-19', 42],
            'half from a negative exponent' => ['5000000000000000000e-19', 1],
            'zero times a huge exponent' => ['0e+1000000000', 0],
            'empty fraction times a huge exponent' => ['.e+1000000000', 0],
            'float past the column maximum' => [9.0e19, PHP_INT_MAX],
            'float at the platform maximum' => [(float) PHP_INT_MAX, PHP_INT_MAX],
            'leading nul' => ["\0" . '42', 0],
            'trailing nul' => ['42' . "\0", 42],
            'form feed' => ["\f42", 42],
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
