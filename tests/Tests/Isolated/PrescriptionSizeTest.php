<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated;

use OpenEMR\Rx\Prescription;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[Group('isolated')]
final class PrescriptionSizeTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function strengthProvider(): array
    {
        return [
            'decimal point' => ['2.5', '2.5'],
            'decimal comma' => ['2,5', '2,5'],
            'ratio' => ['1:1000', '1:1000'],
            'combination' => ['5/325', '5/325'],
            'range' => ['1-2', '1-2'],
            'surrounding whitespace' => ['  10 ', '10'],
        ];
    }

    #[DataProvider('strengthProvider')]
    public function testSetSizeKeepsStrengthAsEntered(string $input, string $expected): void
    {
        $prescription = (new ReflectionClass(Prescription::class))->newInstanceWithoutConstructor();

        $prescription->set_size($input);

        $this->assertSame($expected, $prescription->get_size());
    }

    public function testSetSizeIgnoresNull(): void
    {
        $prescription = (new ReflectionClass(Prescription::class))->newInstanceWithoutConstructor();
        $prescription->set_size('5');

        $prescription->set_size(null);

        $this->assertSame('5', $prescription->get_size());
    }
}
