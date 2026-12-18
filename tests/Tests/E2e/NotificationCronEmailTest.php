<?php

/**
 * E2E test for the faxsms notification cron's dedup behavior.
 *
 * Verifies that marking an appointment as notified (email or SMS) sets the
 * per-channel alert flag without clobbering pc_apptstatus, and that the
 * dedup query correctly excludes already-notified appointments.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\E2e;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\FaxSMS\Enums\NotificationChannel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NotificationCronEmailTest extends TestCase
{
    private const TEST_EMAIL = 'test-notification-cron@example.com';
    private const NOTIFICATION_HOURS = 24;

    private bool $hadTestRun = false;
    private bool|int|null $previousTestRun = null;
    private int $testPatientPid = 0;
    private int $testEventEid = 0;

    public static function setUpBeforeClass(): void
    {
        $faxSmsPath = OEGlobalsBag::getInstance()->getProjectDir()
            . '/interface/modules/custom_modules/oe-module-faxsms';

        // Load only the dedup helpers, without initializing the cron's delivery services.
        require_once $faxSmsPath . '/src/Enums/NotificationChannel.php';
        require_once $faxSmsPath . '/library/rc_sms_notification_helpers.php';
    }

    protected function setUp(): void
    {
        // The update function reads global $bTestRun — ensure it's off
        $globals = OEGlobalsBag::getInstance();
        // The helper's global declaration can leave a null entry. Restore it separately from an absent key.
        $this->hadTestRun = $globals->has('bTestRun');
        $previous = $globals->get('bTestRun');
        self::assertTrue($previous === null || is_bool($previous) || is_int($previous));
        $this->previousTestRun = $previous;
        $globals->set('bTestRun', 0);

        $this->insertTestPatient();
        $this->insertTestAppointment();
    }

    protected function tearDown(): void
    {
        $globals = OEGlobalsBag::getInstance();
        if ($this->hadTestRun) {
            $globals->set('bTestRun', $this->previousTestRun);
        } else {
            $globals->remove('bTestRun');
        }

        if ($this->testEventEid > 0) {
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM openemr_postcalendar_events WHERE pc_eid = ?',
                [$this->testEventEid],
            );
        }
        if ($this->testPatientPid > 0) {
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM patient_data WHERE pid = ?',
                [$this->testPatientPid],
            );
        }
    }

    #[Test]
    public function emailDedupDoesNotClobberAppointmentStatus(): void
    {
        $this->assertInitialState();

        $this->assertAppointmentFoundBy(NotificationChannel::EMAIL);

        rc_sms_notification_cron_update_entry(
            NotificationChannel::EMAIL,
            $this->testPatientPid,
            $this->testEventEid,
        );

        $row = $this->fetchEvent();
        $this->assertSame('-', $row['pc_apptstatus'], 'pc_apptstatus must not be overwritten');
        $this->assertSame('YES', $row['pc_sendalertemail'], 'pc_sendalertemail should be YES');
        $this->assertSame('NO', $row['pc_sendalertsms'], 'pc_sendalertsms should remain NO');

        $this->assertAppointmentNotFoundBy(
            NotificationChannel::EMAIL,
            'Already-notified appointment must be excluded by dedup',
        );
    }

    #[Test]
    public function smsDedupDoesNotClobberAppointmentStatus(): void
    {
        $this->assertInitialState();

        $this->assertAppointmentFoundBy(NotificationChannel::SMS);

        rc_sms_notification_cron_update_entry(
            NotificationChannel::SMS,
            $this->testPatientPid,
            $this->testEventEid,
        );

        $row = $this->fetchEvent();
        $this->assertSame('-', $row['pc_apptstatus'], 'pc_apptstatus must not be overwritten');
        $this->assertSame('YES', $row['pc_sendalertsms'], 'pc_sendalertsms should be YES');
        $this->assertSame('NO', $row['pc_sendalertemail'], 'pc_sendalertemail should remain NO');

        $this->assertAppointmentNotFoundBy(
            NotificationChannel::SMS,
            'Already-notified appointment must be excluded by dedup',
        );
    }

    #[Test]
    public function cancelledAppointmentIsExcludedFromNotification(): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE openemr_postcalendar_events SET pc_apptstatus = 'x' WHERE pc_eid = ?",
            [$this->testEventEid],
        );

        $this->assertAppointmentNotFoundBy(
            NotificationChannel::EMAIL,
            'Cancelled appointment must be excluded',
        );
        $this->assertAppointmentNotFoundBy(
            NotificationChannel::SMS,
            'Cancelled appointment must be excluded',
        );
    }

    #[Test]
    public function emailDedupDoesNotAffectSmsDedupAndViceVersa(): void
    {
        // Mark as email-notified
        rc_sms_notification_cron_update_entry(
            NotificationChannel::EMAIL,
            $this->testPatientPid,
            $this->testEventEid,
        );

        // SMS query should still find the appointment (only email flag is set)
        $this->assertAppointmentFoundBy(NotificationChannel::SMS);
        $this->assertAppointmentNotFoundBy(NotificationChannel::EMAIL);

        // Now mark as SMS-notified too
        rc_sms_notification_cron_update_entry(
            NotificationChannel::SMS,
            $this->testPatientPid,
            $this->testEventEid,
        );

        // Both channels should now exclude it
        $this->assertAppointmentNotFoundBy(NotificationChannel::EMAIL);
        $this->assertAppointmentNotFoundBy(NotificationChannel::SMS);

        // Appointment status still untouched
        $row = $this->fetchEvent();
        $this->assertSame('-', $row['pc_apptstatus']);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function insertTestPatient(): void
    {
        // patient_data.id auto-increments, but pid defaults to zero.
        $pid = QueryUtils::fetchSingleValue(
            'SELECT COALESCE(MAX(pid), 0) + 1 AS next_pid FROM patient_data',
            'next_pid',
        );
        $this->assertIsNumeric($pid);
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO patient_data (
                pid,
                fname,
                lname,
                email,
                hipaa_allowemail,
                hipaa_allowsms,
                phone_cell,
                title
            ) VALUES (
                ?, 'TestCron', 'Patient', ?, 'YES', 'YES', '5551234567', 'Mr.'
            )
            SQL,
            [$pid, self::TEST_EMAIL],
        );
        $this->testPatientPid = (int) $pid;
        $this->assertGreaterThan(0, $this->testPatientPid);
    }

    private function insertTestAppointment(): void
    {
        // Compute the date faxsms_getAlertPatientData() will query for
        $adjHour = (int) date('H') + self::NOTIFICATION_HOURS;
        $timestamp = mktime($adjHour, 0, 0, (int) date('m'), (int) date('d'), (int) date('Y'));
        $this->assertIsInt($timestamp);
        $eventDate = date('Y-m-d', $timestamp);

        $eid = QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO openemr_postcalendar_events (
                pc_pid, pc_aid, pc_eventDate, pc_endDate,
                pc_startTime, pc_endTime, pc_duration, pc_catid,
                pc_apptstatus, pc_sendalertemail, pc_sendalertsms,
                pc_recurrtype, pc_facility, pc_title
            ) VALUES (
                ?, 1, ?, ?, '12:00:00', '12:30:00', 1800, 5,
                '-', 'NO', 'NO', 0, 3, 'Test Notification Cron'
            )
            SQL,
            [$this->testPatientPid, $eventDate, $eventDate],
        );
        $this->testEventEid = (int) $eid;
        $this->assertGreaterThan(0, $this->testEventEid);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchEvent(): array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT pc_apptstatus, pc_sendalertemail, pc_sendalertsms'
            . ' FROM openemr_postcalendar_events WHERE pc_eid = ?',
            [$this->testEventEid],
        );
        $this->assertIsArray($row);
        /** @var array{pc_apptstatus: string, pc_sendalertemail: string, pc_sendalertsms: string} $row */
        return $row;
    }

    private function assertInitialState(): void
    {
        $row = $this->fetchEvent();
        $this->assertSame('-', $row['pc_apptstatus']);
        $this->assertSame('NO', $row['pc_sendalertemail']);
        $this->assertSame('NO', $row['pc_sendalertsms']);
    }

    private function assertAppointmentFoundBy(NotificationChannel $channel): void
    {
        $appointments = faxsms_getAlertPatientData($channel, self::NOTIFICATION_HOURS);
        $this->assertTrue(
            $this->eventInResults($appointments),
            "Appointment should be found by {$channel->value} query",
        );
    }

    private function assertAppointmentNotFoundBy(
        NotificationChannel $channel,
        string $message = '',
    ): void {
        $appointments = faxsms_getAlertPatientData($channel, self::NOTIFICATION_HOURS);
        $this->assertFalse(
            $this->eventInResults($appointments),
            $message ?: "Appointment should NOT be found by {$channel->value} query",
        );
    }

    /**
     * @param list<array<mixed>> $appointments
     */
    private function eventInResults(array $appointments): bool
    {
        foreach ($appointments as $appt) {
            $eid = $appt['pc_eid'] ?? 0;
            if (is_numeric($eid) && (int) $eid === $this->testEventEid) {
                return true;
            }
        }
        return false;
    }
}
