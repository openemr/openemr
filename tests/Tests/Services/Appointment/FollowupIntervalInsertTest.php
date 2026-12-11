<?php

/**
 * Database test: InsertEvent() stores the follow-up interval posted by the appointment editor.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Appointment;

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
        ]);

        $this->assertSame(
            [['pc_title' => self::TITLE, 'pc_followup_interval' => $expected]],
            QueryUtils::fetchRecords(
                'SELECT pc_title, pc_followup_interval FROM openemr_postcalendar_events WHERE pc_eid = ?',
                [$eventId]
            )
        );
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
            'duplicated' => [['form_action' => 'duplicate', 'form_followup_interval' => '4 wks'], null],
        ];
    }
}
