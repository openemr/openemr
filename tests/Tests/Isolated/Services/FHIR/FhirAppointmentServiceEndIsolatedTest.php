<?php

/**
 * Isolated FhirAppointmentService end Test
 *
 * The end of a FHIR Appointment: its start plus its length, whatever the stored end time is, as
 * an end past midnight is stored counting on from the start's midnight (34:30:00).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\FHIR;

use OpenEMR\Services\FHIR\FhirAppointmentService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[Group('isolated')]
final class FhirAppointmentServiceEndIsolatedTest extends TestCase
{
    private string $timezone;

    /** A timezone without clock changes, so that a length in seconds always ends at the same clock time. */
    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    /** Puts the timezone back. */
    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
    }

    /**
     * @return array<string, array{string, int|string|null, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function endProvider(): array
    {
        // start, length (seconds), stored end, the end expected
        return [
            'the same day' => ['09:30:00', 1800, '10:00:00', '2026-03-09T10:00:00'],
            'a length read as text' => ['09:30:00', '1800', '10:00:00', '2026-03-09T10:00:00'],
            'at midnight, an all-day one' => ['00:00:00', 86400, '24:00:00', '2026-03-10T00:00:00'],
            'past midnight' => ['23:30:00', 3600, '24:30:00', '2026-03-10T00:30:00'],
            'past midnight, stored as the time of day' => ['23:30:00', 3600, '00:30:00', '2026-03-10T00:30:00'],
            'past 24 hours' => ['09:30:00', 90000, '34:30:00', '2026-03-10T10:30:00'],
            '31 days' => ['09:30:00', 2678400, '753:30:00', '2026-04-09T09:30:00'],
            'no length, on a Visit List' => ['09:30:00', 0, '09:30:00', '2026-03-09T09:30:00'],
            'no length, the stored end' => ['09:30:00', 0, '10:00:00', '2026-03-09T10:00:00'],
            'a length that was not read' => ['09:30:00', null, '10:00:00', '2026-03-09T10:00:00'],
        ];
    }

    /** The end is the length after the start, and the stored end time only when there is no length. */
    #[DataProvider('endProvider')]
    public function testTheEndIsTheStartPlusTheLength(string $start, int|string|null $duration, string $storedEnd, string $expected): void
    {
        // Its constructor reads the database, which an appointment with no category doesn't need.
        $service = (new ReflectionClass(FhirAppointmentService::class))->newInstanceWithoutConstructor();

        $appointment = $service->parseOpenEMRRecord([
            'pc_uuid' => '9d0c5f3e-0000-4000-8000-000000000001',
            'pc_time' => '2026-03-01 08:00:00',
            'pc_apptstatus' => '-',
            'pc_eventDate' => '2026-03-09',
            'pc_startTime' => $start,
            'pc_endTime' => $storedEnd,
            'pc_duration' => $duration,
        ]);

        $this->assertSame('2026-03-09T' . $start . '+00:00', $appointment->getStart()->getValue());
        $this->assertSame($expected . '+00:00', $appointment->getEnd()->getValue());
    }
}
