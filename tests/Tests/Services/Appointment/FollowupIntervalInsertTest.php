<?php

/**
 * Database test: InsertEvent() stores the follow-up interval posted by the appointment editor,
 * or the one a repeating appointment being split keeps (also on a payment check-in).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Appointment;

use OpenEMR\Appointment\FollowupInterval;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FollowupIntervalInsertTest extends TestCase
{
    private const TITLE = 'FollowupIntervalInsertTest';

    public static function setUpBeforeClass(): void
    {
        require_once OEGlobalsBag::getInstance()->getSrcDir() . '/encounter_events.inc.php';
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM openemr_postcalendar_events WHERE pc_title = ?',
            [self::TITLE]
        );
        CurrentRequest::reset();
    }

    /**
     * @param array<string, string> $form
     */
    #[DataProvider('forms')]
    public function testStoresThePostedInterval(array $form, ?string $expected): void
    {
        CurrentRequest::set(new HttpRestRequest([], $form));

        $this->assertSame($expected, $this->storedInterval(self::insert([])));
    }

    public function testASplitKeepsTheSeriesIntervalWhenTheFormHasNone(): void
    {
        CurrentRequest::set(new HttpRestRequest([], ['form_action' => 'save', 'form_followup_interval' => '4 wks']));
        $series = self::insert([]);

        $noField = new HttpRestRequest([], ['form_action' => 'save']);
        $cleared = new HttpRestRequest([], ['form_action' => 'save', 'form_followup_interval' => '']);
        $typed = new HttpRestRequest([], ['form_action' => 'save', 'form_followup_interval' => '6 wks']);
        $this->assertSame('4 wks', FollowupInterval::kept($noField->request, $series));
        $this->assertSame('', FollowupInterval::kept($cleared->request, $series));
        $this->assertSame('6 wks', FollowupInterval::kept($typed->request, $series));

        CurrentRequest::set($noField);
        $split = self::insert(['followup_interval' => FollowupInterval::kept($noField->request, $series)]);
        $this->assertSame('4 wks', $this->storedInterval($split));

        CurrentRequest::set($cleared);
        $split = self::insert(['followup_interval' => FollowupInterval::kept($cleared->request, $series)]);
        $this->assertNull($this->storedInterval($split));
    }

    public function testADuplicateWithoutTheFieldKeepsItsSourceInterval(): void
    {
        CurrentRequest::set(new HttpRestRequest([], ['form_action' => 'save', 'form_followup_interval' => '4 wks']));
        $source = self::insert([]);

        // The dialog has no field when Show Appointment Follow-up is off; the copy keeps the source's.
        $noField = new HttpRestRequest([], ['form_action' => 'duplicate']);
        CurrentRequest::set($noField);
        $copy = self::insert(['followup_interval' => FollowupInterval::kept($noField->request, $source)]);
        $this->assertSame('4 wks', $this->storedInterval($copy));

        // A blank field still clears it on the copy.
        $cleared = new HttpRestRequest([], ['form_action' => 'duplicate', 'form_followup_interval' => '']);
        CurrentRequest::set($cleared);
        $copy = self::insert(['followup_interval' => FollowupInterval::kept($cleared->request, $source)]);
        $this->assertNull($this->storedInterval($copy));
    }

    public function testAPaymentCheckInOfARepeatingAppointmentKeepsItsCommentAndInterval(): void
    {
        CurrentRequest::set(new HttpRestRequest([], ['form_action' => 'save', 'form_followup_interval' => '4 wks']));
        $series = self::insert(['form_comments' => 'Bring the list', 'recurrspec' => ['exdate' => '']]);

        update_event($series, new \DateTimeImmutable('2026-12-21'));

        $this->assertSame(
            [['pc_hometext' => 'Bring the list', 'pc_followup_interval' => '4 wks']],
            QueryUtils::fetchRecords(
                'SELECT pc_hometext, pc_followup_interval FROM openemr_postcalendar_events WHERE pc_title = ? AND pc_eid <> ?',
                [self::TITLE, $series]
            )
        );
    }

    private function storedInterval(int $eventId): ?string
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT pc_title, pc_followup_interval FROM openemr_postcalendar_events WHERE pc_eid = ?',
            [$eventId]
        );
        $this->assertCount(1, $rows);
        $this->assertSame(self::TITLE, $rows[0]['pc_title']);
        $interval = $rows[0]['pc_followup_interval'];
        $this->assertTrue($interval === null || is_string($interval));
        return $interval;
    }

    /**
     * @param array<string, string|array<string, string>|null> $extra
     */
    private static function insert(array $extra): int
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
            ...$extra,
        ]);
        self::assertIsInt($eventId);
        return $eventId;
    }

    /**
     * @return array<string, array{array<string, string>, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function forms(): array
    {
        return [
            'typed' => [['form_action' => 'save', 'form_followup_interval' => '4 wks'], '4 wks'],
            'blank' => [['form_action' => 'save', 'form_followup_interval' => ''], null],
            'no field' => [['form_action' => 'save'], null],
            'duplicated' => [['form_action' => 'duplicate', 'form_followup_interval' => '4 wks'], '4 wks'],
        ];
    }
}
