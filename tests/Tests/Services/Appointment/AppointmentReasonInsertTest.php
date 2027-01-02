<?php

/**
 * Database test: an appointment's reasons are stored in order with their codes, kept or dropped as the
 * follow-up is, and offered from the Appointment Reasons list.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2027 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Appointment;

use OpenEMR\Appointment\AppointmentReason;
use OpenEMR\Appointment\AppointmentReasonList;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\ParameterBag;

final class AppointmentReasonInsertTest extends TestCase
{
    private const TITLE = 'AppointmentReasonInsertTest';

    private string $tag;

    public static function setUpBeforeClass(): void
    {
        require_once OEGlobalsBag::getInstance()->getSrcDir() . '/encounter_events.inc.php';
        require_once OEGlobalsBag::getInstance()->getSrcDir() . '/appointments.inc.php';
    }

    protected function setUp(): void
    {
        // Rows of its own, so options a site has added or turned off don't matter.
        $this->tag = bin2hex(random_bytes(4));
        $this->option('appt_reason_groups', 'late', 'Late', 99999, 1);
        $this->option('appt_reason_groups', 'early', 'Early', -99999, 1);
        $this->option('appt_reason_groups', 'gone', 'Gone', 1, 0);
        $this->option('appt_reasons', 'a', 'Ache', 2, 1, 'SNOMED-CT:111', 'late');
        $this->option('appt_reasons', 'b', 'Burn', 1, 1, 'ICD10:T30.0;SNOMED-CT:222', 'late');
        $this->option('appt_reasons', 'c', 'Cut', 3, 1, '', 'early');
        $this->option('appt_reasons', 'd', 'Dizzy', 4, 1, 'SNOMED-CT:444', 'gone');
        $this->option('appt_reasons', 'e', 'Off', 5, 0, 'SNOMED-CT:555', 'early');
        $this->option('appt_reasons', 'f', 'Two; in one', 6, 1, 'SNOMED-CT:666', 'early');
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM openemr_postcalendar_events WHERE pc_title = ?', [self::TITLE]);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE lname = ?', [self::TITLE]);
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM list_options WHERE list_id IN ('appt_reasons', 'appt_reason_groups') AND option_id LIKE ?",
            ['%' . $this->tag]
        );
    }

    public function testTheMenuOffersTheActiveReasonsByGroup(): void
    {
        $offered = array_values(array_filter(
            AppointmentReasonList::choices(),
            fn(array $choice): bool => str_ends_with($choice['title'], $this->tag)
        ));

        $this->assertSame([
            ['title' => "Cut $this->tag", 'code' => '', 'group' => "Early $this->tag"],
            ['title' => "Burn $this->tag", 'code' => '222', 'group' => "Late $this->tag"],
            ['title' => "Ache $this->tag", 'code' => '111', 'group' => "Late $this->tag"],
            // Its group is turned off.
            ['title' => "Dizzy $this->tag", 'code' => '444', 'group' => xl('Other')],
        ], $offered);
    }

    public function testPostedReasonsAreStoredInOrderWithTheirCodes(): void
    {
        $post = new ParameterBag(['form_reason' => "Burn $this->tag; my knee; Ache $this->tag; Off $this->tag"]);
        $posted = AppointmentReason::posted($post, true, 0);
        $this->assertInstanceOf(AppointmentReason::class, $posted);

        $stored = AppointmentReason::stored(self::insert($posted));

        $this->assertSame("Burn $this->tag; my knee; Ache $this->tag; Off $this->tag", $stored->text);
        $this->assertSame('SNOMED-CT:222;;SNOMED-CT:111;SNOMED-CT:555', $stored->codes);
    }

    public function testAListTitleWithANoBreakSpaceKeepsItsCode(): void
    {
        $this->option('appt_reasons', 'g', "Knee\u{a0}pain", 7, 1, 'SNOMED-CT:777', 'early');

        $posted = AppointmentReason::posted(new ParameterBag(['form_reason' => "Knee pain $this->tag"]), true, 0);

        $this->assertSame('SNOMED-CT:777', $posted?->codes);
    }

    public function testNoReasonIsStoredAsNull(): void
    {
        foreach ([new AppointmentReason(), null] as $reason) {
            $row = QueryUtils::querySingleRow(
                'SELECT pc_reason, pc_reason_code FROM openemr_postcalendar_events WHERE pc_eid = ?',
                [self::insert($reason)]
            );
            $this->assertSame(['pc_reason' => null, 'pc_reason_code' => null], $row);
        }
    }

    public function testACopyKeepsTheReasonsUnlessTheyWerePostedOrItIsForAnotherPatient(): void
    {
        $source = self::insert(new AppointmentReason('Old; typed', 'SNOMED-CT:9;'));
        // Set the patient directly: InsertEvent() would also add a Flow Board row for one.
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_pid = 1 WHERE pc_eid = ?', [$source]);

        $same = AppointmentReason::kept(new ParameterBag(['form_pid' => '1']), true, $source);
        $this->assertSame(['Old; typed', 'SNOMED-CT:9;'], [$same->text, $same->codes]);
        $this->assertSame('', AppointmentReason::kept(new ParameterBag(['form_pid' => '2']), true, $source)->text);
        $this->assertSame('', AppointmentReason::kept(new ParameterBag(['form_pid' => '1', 'form_reason' => '']), true, $source)->text);
        // While the setting is off, what was posted doesn't count.
        $this->assertSame('Old; typed', AppointmentReason::kept(new ParameterBag(['form_pid' => '1', 'form_reason' => 'x']), false, $source)->text);
        // A reason no longer on the list keeps its code when the order changes.
        $this->assertSame(';SNOMED-CT:9', AppointmentReason::kept(new ParameterBag(['form_pid' => '1', 'form_reason' => 'typed; Old']), true, $source)->codes);
    }

    public function testAPaymentCheckInOfARepeatingAppointmentKeepsItsReasons(): void
    {
        $series = self::insert(new AppointmentReason('Fever; typed', 'SNOMED-CT:386661006;'), [
            'form_repeat' => '1',
            'recurrspec' => [
                'event_repeat_freq' => '1',
                'event_repeat_freq_type' => '1',
                'event_repeat_on_num' => '1',
                'event_repeat_on_day' => '0',
                'event_repeat_on_freq' => '0',
                'exdate' => '',
            ],
            'form_enddate' => '2027-03-01',
        ]);

        update_event($series, new \DateTimeImmutable('2026-12-21'));

        $this->assertSame(
            [['pc_reason' => 'Fever; typed', 'pc_reason_code' => 'SNOMED-CT:386661006;']],
            QueryUtils::fetchRecords(
                'SELECT pc_reason, pc_reason_code FROM openemr_postcalendar_events WHERE pc_title = ? AND pc_eid <> ?',
                [self::TITLE, $series]
            )
        );
    }

    public function testADocumentGetsTheReasonFromTheAppointmentsOfTheDay(): void
    {
        $pid = QueryUtils::fetchSingleValue('SELECT MAX(pid) + 1 AS pid FROM patient_data', 'pid') ?? 1;
        $this->assertIsNumeric($pid);
        QueryUtils::sqlStatementThrowException('INSERT INTO patient_data (pid, lname) VALUES (?, ?)', [$pid, self::TITLE]);
        $eventId = self::insert(new AppointmentReason('Fever'));
        QueryUtils::sqlStatementThrowException('UPDATE openemr_postcalendar_events SET pc_pid = ? WHERE pc_eid = ?', [$pid, $eventId]);

        $events = fetchEvents('2026-12-14', '2026-12-14', ' AND pc_pid = ? ', null, false, 0, [$pid]);

        $this->assertSame('Fever', AppointmentReason::chiefComplaint('', $events, $pid));
        $this->assertSame('', AppointmentReason::chiefComplaint('', $events, (int) $pid + 1));
    }

    private function option(string $list, string $id, string $title, int $seq, int $active, string $codes = '', string $group = ''): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO list_options (list_id, option_id, title, seq, activity, codes, subtype) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$list, $id . $this->tag, "$title $this->tag", $seq, $active, $codes, $group === '' ? '' : $group . $this->tag]
        );
    }

    /**
     * @param array<string, int|string|array<string, string>|null> $extra
     */
    private static function insert(?AppointmentReason $reason, array $extra = []): int
    {
        $eventId = InsertEvent([
            'form_category' => 5,
            'form_provider' => 1,
            'form_title' => self::TITLE,
            'form_comments' => '',
            'form_enddate' => null,
            'form_allday' => 0,
            'form_apptstatus' => '-',
            'form_prefcat' => 0,
            'event_date' => '2026-12-14',
            'duration' => 900,
            'recurrspec' => [],
            'starttime' => '09:00:00',
            'endtime' => '09:15:00',
            'locationspec' => '',
            'facility' => 0,
            'billing_facility' => 0,
            'appointment_reason' => $reason,
            ...$extra,
        ]);
        self::assertIsInt($eventId);
        return $eventId;
    }
}
