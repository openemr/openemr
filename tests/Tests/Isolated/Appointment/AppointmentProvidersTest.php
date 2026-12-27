<?php

/**
 * Isolated AppointmentProviders Test
 *
 * Reading users rows into the appointment editor's provider list.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment;

use OpenEMR\Appointment\AppointmentProviders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AppointmentProvidersTest extends TestCase
{
    public function testStringAndIntegerColumns(): void
    {
        $this->assertSame(
            [
                ['id' => 7, 'fname' => 'Ann', 'lname' => 'Lee', 'active' => true],
                ['id' => 8, 'fname' => '', 'lname' => 'Kim', 'active' => false],
            ],
            AppointmentProviders::fromRows([
                ['id' => '7', 'fname' => 'Ann', 'lname' => 'Lee', 'active' => '1'],
                ['id' => 8, 'fname' => null, 'lname' => 'Kim', 'active' => 0],
            ])
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('badRowProvider')]
    public function testANonIntegerIdOrActiveIsRefused(array $row): void
    {
        $this->expectException(\UnexpectedValueException::class);

        AppointmentProviders::fromRows([$row]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badRowProvider(): array
    {
        return [
            'missing id' => [['fname' => 'Ann', 'lname' => 'Lee', 'active' => '1']],
            'non-numeric id' => [['id' => 'x7', 'fname' => 'Ann', 'lname' => 'Lee', 'active' => '1']],
            'null active' => [['id' => '7', 'fname' => 'Ann', 'lname' => 'Lee', 'active' => null]],
        ];
    }
}
