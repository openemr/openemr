<?php

/**
 * AppointmentSharingTest
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment;

use OpenEMR\Appointment\AppointmentSharing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AppointmentSharingTest extends TestCase
{
    #[DataProvider('values')]
    public function testReadsAStoredOrGivenSharing(mixed $sharing, int $of, bool $shared): void
    {
        $this->assertSame($of, AppointmentSharing::of($sharing));
        $this->assertSame($shared, AppointmentSharing::isShared($sharing));
    }

    /**
     * @return array<string, array{mixed, int, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function values(): array
    {
        return [
            'private' => ['0', 0, false],
            'public' => ['1', 1, true],
            'busy-only' => [2, 2, false],
            'global' => [3, 3, true],
            // A new appointment is public; text of one whose sharing is unknown isn't copied.
            'not set' => [null, 1, false],
            'not a sharing' => ['7', 1, false],
            'not a number' => ['x', 1, false],
        ];
    }

    #[DataProvider('viewers')]
    public function testSeesTheDetailsOfASharedOrTheirOwnAppointment(mixed $sharing, mixed $informant, string $user, bool $seen): void
    {
        $this->assertSame($seen, AppointmentSharing::seenBy($sharing, $informant, $user));
    }

    /**
     * @return array<string, array{mixed, mixed, string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function viewers(): array
    {
        return [
            'public, someone else\'s' => ['1', '7', '8', true],
            'global, someone else\'s' => [3, '7', '8', true],
            'private, their own' => ['0', '7', '7', true],
            'private, as stored as a number' => [0, 7, '7', true],
            'private, someone else\'s' => ['0', '7', '8', false],
            'busy-only, someone else\'s' => [2, '7', '8', false],
            'private, no author' => ['0', null, '7', false],
            'private, unknown user' => ['0', '', '', false],
        ];
    }
}
