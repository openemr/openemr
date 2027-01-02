<?php

/**
 * Batch processing of patient reminders keeps each patient's due reminders.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yezheng Li <16505983+yezhengli-Mr9@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Yezheng Li <16505983+yezhengli-Mr9@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\ClinicalDecisionRules;

use Closure;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;

final class PatientRemindersTest extends TestCase
{
    private const string RULE = 'test_batch_reminder';
    private const string TARGET_DATE = '2026-12-01 12:00:00';
    private const string SENT_DATE = '2026-11-01 12:00:00';
    private const array PATIENT_IDS = [950001, 950002, 950003, 950004, 950005];
    private bool $initializedAuditSetting = false;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 4) . '/library/reminders.php';
        if (!array_key_exists('audit_events_cdr', $GLOBALS)) {
            $GLOBALS['audit_events_cdr'] = false;
            $this->initializedAuditSetting = true;
        }
    }

    private function createFixtures(): void
    {
        self::assertSame([], QueryUtils::fetchRecords(
            'SELECT pid FROM patient_data WHERE pid IN (?, ?, ?, ?, ?)',
            self::PATIENT_IDS
        ));
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO clinical_rules (id, pid, patient_reminder_flag, cqm_flag, amc_flag) VALUES (?, 0, 1, 0, 0)',
            [self::RULE]
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO rule_target (id, group_id, method) VALUES (?, 1, ?)',
            [self::RULE, 'target_interval']
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO rule_action (id, group_id, category, item) VALUES (?, 1, ?, ?)',
            [self::RULE, 'test', 'batch']
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO rule_action_item (category, item, reminder_message) VALUES (?, ?, ?)',
            ['test', 'batch', 'Batch reminder']
        );
        foreach (self::PATIENT_IDS as $patientId) {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO patient_data (pid, fname, lname, DOB) VALUES (?, ?, ?, ?)',
                [$patientId, 'Batch', 'Test', '1980-01-01']
            );
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO patient_reminders (pid, due_status, category, item, date_created, date_sent) VALUES (?, ?, ?, ?, ?, ?)',
                [$patientId, 'past_due', 'test', 'batch', self::SENT_DATE, self::SENT_DATE]
            );
        }
    }

    protected function tearDown(): void
    {
        if ($this->initializedAuditSetting) {
            unset($GLOBALS['audit_events_cdr']);
        }
    }

    public function testEachPatientKeepsItsReminderAcrossMultipleBatchesAndRepeatedProcessing(): void
    {
        $this->withFixtures(function (): void {
            $before = [];
            foreach (self::PATIENT_IDS as $patientId) {
                $before[$patientId] = $this->fixtureReminders($patientId);
                self::assertCount(1, $before[$patientId]);
                self::assertNotEmpty(test_rules_clinic(0, 'patient_reminder', self::TARGET_DATE, 'reminders-due', $patientId));
            }

            $first = $this->numberOfPatients(self::PATIENT_IDS[0]) + 1;
            for ($pass = 0; $pass < 2; $pass++) {
                foreach ([0, 2, 4] as $offset) {
                    update_reminders(self::TARGET_DATE, '', $first + $offset, min(2, count(self::PATIENT_IDS) - $offset));
                }
                foreach ($before as $patientId => $reminders) {
                    self::assertSame($reminders, $this->fixtureReminders($patientId));
                    self::assertSame([], $this->fixtureReminders($patientId, 'unsent'));
                }
            }
        });
    }

    public function testEmptyBatchCannotInactivateRemindersOutsideItsScope(): void
    {
        $this->withFixtures(function (): void {
            $before = [];
            foreach (self::PATIENT_IDS as $patientId) {
                $before[$patientId] = $this->fixtureReminders($patientId);
            }
            $log = update_reminders(self::TARGET_DATE, null, $this->numberOfPatients() + 1, 2);
            self::assertSame(0, array_sum($log));
            foreach ($before as $patientId => $reminders) {
                self::assertSame($reminders, $this->fixtureReminders($patientId));
            }
        });
    }

    /** @param string|array<array-key, int> $scope */
    #[DataProvider('patientScopes')]
    public function testCommaSeparatedAndArrayScopesFetchEveryRequestedPatient(string|array $scope): void
    {
        $this->withFixtures(function () use ($scope): void {
            $rows = patient_fetch_reminders($scope);
            self::assertCount(2, $rows);
            self::assertEqualsCanonicalizing([950001, 950002], array_column($rows, 'pid'));
        });
    }

    /**
     * @return array<string, array{string|array<array-key, int>}>
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function patientScopes(): array
    {
        return [
            'comma-separated' => ['950001,950002'],
            'array' => [[950001, 950002]],
            'named-array' => [['first' => 950001, 'second' => 950002]],
        ];
    }

    private function numberOfPatients(?int $beforePid = null): int
    {
        $count = QueryUtils::fetchSingleValue(
            $beforePid === null
                ? 'SELECT COUNT(*) AS count FROM patient_data'
                : 'SELECT COUNT(*) AS count FROM patient_data WHERE pid < ?',
            'count',
            $beforePid === null ? [] : [$beforePid]
        );
        if (!is_numeric($count)) {
            throw new UnexpectedValueException('Could not determine the reminder fixture batch position');
        }
        return (int) $count;
    }

    /** @param Closure(): void $test */
    private function withFixtures(Closure $test): void
    {
        try {
            QueryUtils::inTransaction(function () use ($test): never {
                $this->createFixtures();
                $test();
                throw new ReminderFixtureRollback();
            });
        } catch (ReminderFixtureRollback) {
            // Roll back successful assertions as well; other failures propagate.
        }
    }

    /** @return list<array<array-key, mixed>> */
    private function fixtureReminders(int $patientId, string $type = ''): array
    {
        $fixtures = [];
        foreach (patient_fetch_reminders($patientId, $type) as $reminder) {
            if (is_array($reminder) && ($reminder['category'] ?? null) === 'test' && ($reminder['item'] ?? null) === 'batch') {
                $fixtures[] = $reminder;
            }
        }
        return $fixtures;
    }
}

final class ReminderFixtureRollback extends RuntimeException
{
}
