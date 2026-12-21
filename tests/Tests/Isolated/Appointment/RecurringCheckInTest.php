<?php

/**
 * RecurringCheckInTest
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment;

use OpenEMR\Appointment\RecurringCheckIn;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecurringCheckInTest extends TestCase
{
    private const SERIES = [
        'pc_pid' => '4',
        'pc_recurrtype' => 1,
        'pc_recurrspec' => 'a:1:{s:6:"exdate";s:0:"";}',
        'pc_eventDate' => '2026-12-14',
        'pc_endDate' => '2027-03-01',
        'pc_startTime' => '09:00:00',
        'pc_endTime' => '09:15:00',
        'pc_duration' => 900,
        'pc_alldayevent' => 0,
        'pc_hometext' => 'Bring the list',
        'pc_followup_interval' => '4 wks',
    ];

    /**
     * @param array<string, int|string|null> $saved
     */
    #[DataProvider('saves')]
    public function testATryAgainKeepsTheDayOnlyWhileTheScheduleIsUnchanged(array $saved, bool $same): void
    {
        $this->assertSame($same, RecurringCheckIn::sameSchedule(self::SERIES, [...self::SERIES, ...$saved]));
    }

    /**
     * @return array<string, array{array<string, int|string|null>, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function saves(): array
    {
        return [
            'nothing changed' => [[], true],
            'its comment' => [['pc_hometext' => 'Fasting'], true],
            'its follow-up' => [['pc_followup_interval' => '6 wks'], true],
            'read back as text' => [['pc_recurrtype' => '1', 'pc_duration' => '900'], true],
            'another patient' => [['pc_pid' => '5'], false],
            'its repeat pattern' => [['pc_recurrspec' => 'a:1:{s:6:"exdate";s:8:"20261221";}'], false],
            'its repeat type' => [['pc_recurrtype' => 2], false],
            'its first date' => [['pc_eventDate' => '2026-12-15'], false],
            'its end date' => [['pc_endDate' => '2026-12-20'], false],
            'its time' => [['pc_startTime' => '10:00:00'], false],
            'its length' => [['pc_duration' => 1800], false],
            'all day' => [['pc_alldayevent' => 1], false],
            'its end date cleared' => [['pc_endDate' => null], false],
        ];
    }
}
