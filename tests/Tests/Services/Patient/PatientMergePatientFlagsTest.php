<?php

/**
 * How a merge folds patient flags.
 *
 * patient_flag holds one row per patient per flag (a unique key on pid and flag_definition_id), so
 * when both charts answered the same flag a plain repoint would collide. The more recently set
 * answer wins; the flags' history moves across whole.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Patient;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\Patient\DuplicatePatientService;
use OpenEMR\Services\Patient\PatientMergeRequest;
use OpenEMR\Services\Patient\PatientMergeService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class PatientMergePatientFlagsTest extends TestCase
{
    /** Flag and answer ids no real row uses; the merge never looks them up. */
    private const FLAG_A = 990_001;
    private const FLAG_B = 990_002;
    private const FLAG_C = 990_003;

    /** @var list<int> */
    private array $createdPids = [];

    /** @var list<string> */
    private array $createdUuids = [];

    protected function tearDown(): void
    {
        foreach ($this->createdPids as $pid) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `patient_flag` WHERE `pid` = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `patient_flag_history` WHERE `pid` = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `patient_data` WHERE `pid` = ?', [$pid]);
        }
        foreach ($this->createdUuids as $uuid) {
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM `uuid_registry` WHERE `table_name` = 'patient_data' AND `uuid` = ?",
                [$uuid]
            );
        }
        $this->createdPids = [];
        $this->createdUuids = [];
    }

    #[Test]
    public function theNewerAnswerWinsForEachFlagBothChartsHave(): void
    {
        $targetPid = $this->createPatient();
        $sourcePid = $this->createPatient();

        // Flag A: the source's answer is newer, so it replaces the target's.
        $this->addFlag($targetPid, self::FLAG_A, 1, '2026-01-01 08:00:00');
        $this->addFlag($sourcePid, self::FLAG_A, 2, '2026-02-01 08:00:00');
        // Flag B: the target's answer is newer, so it stays.
        $this->addFlag($targetPid, self::FLAG_B, 3, '2026-02-01 08:00:00');
        $this->addFlag($sourcePid, self::FLAG_B, 4, '2026-01-01 08:00:00');
        // Flag C: only the source answered it, so it moves across.
        $this->addFlag($sourcePid, self::FLAG_C, 5, '2026-01-15 08:00:00');
        $this->addHistory($sourcePid, self::FLAG_A, 2);
        $this->addHistory($targetPid, self::FLAG_A, 1);

        $result = $this->mergeService()->merge(new PatientMergeRequest(
            targetPid: $targetPid,
            sourcePid: $sourcePid,
            skipIdentityChecks: true,
        ));

        self::assertTrue($result->successful, 'merge reported: ' . ($result->errorMessage ?? ''));
        self::assertSame(
            [self::FLAG_A => 2, self::FLAG_B => 3, self::FLAG_C => 5],
            $this->answers($targetPid)
        );
        self::assertSame([], $this->answers($sourcePid), 'no source flags are left behind');
        $historyRows = QueryUtils::fetchSingleValue('SELECT COUNT(*) AS `n` FROM `patient_flag_history` WHERE `pid` = ?', 'n', [$targetPid]);
        self::assertEquals(2, $historyRows, 'both charts\' history ends up on the target');
    }

    #[Test]
    public function historyMovesEvenWhenTheSourceHasNoCurrentAnswers(): void
    {
        $targetPid = $this->createPatient();
        $sourcePid = $this->createPatient();
        // The source's flag was set and then cleared: history, but no patient_flag row.
        $this->addHistory($sourcePid, self::FLAG_A, 1);

        $result = $this->mergeService()->merge(new PatientMergeRequest(
            targetPid: $targetPid,
            sourcePid: $sourcePid,
            skipIdentityChecks: true,
        ));

        self::assertTrue($result->successful, 'merge reported: ' . ($result->errorMessage ?? ''));
        $count = static fn(int $pid): mixed => QueryUtils::fetchSingleValue('SELECT COUNT(*) AS `n` FROM `patient_flag_history` WHERE `pid` = ?', 'n', [$pid]);
        self::assertEquals(1, $count($targetPid));
        self::assertEquals(0, $count($sourcePid));
    }

    /**
     * @return array<int, int> flag id => answer id
     */
    private function answers(int $pid): array
    {
        $answers = [];
        foreach (QueryUtils::fetchRecords('SELECT `flag_definition_id`, `flag_option_id` FROM `patient_flag` WHERE `pid` = ? ORDER BY `flag_definition_id`', [$pid]) as $row) {
            self::assertIsNumeric($row['flag_definition_id'] ?? null);
            self::assertIsNumeric($row['flag_option_id'] ?? null);
            $answers[(int) $row['flag_definition_id']] = (int) $row['flag_option_id'];
        }

        return $answers;
    }

    private function addFlag(int $pid, int $flagId, int $optionId, string $updatedAt): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `patient_flag` (`pid`, `flag_definition_id`, `flag_option_id`, `note`, `updated_by`, `updated_at`)
             VALUES (?, ?, ?, ?, 1, ?)',
            [$pid, $flagId, $optionId, '', $updatedAt]
        );
    }

    private function addHistory(int $pid, int $flagId, int $optionId): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `patient_flag_history` (`pid`, `flag_definition_id`, `old_option_id`, `new_option_id`, `note`, `changed_by`, `changed_at`)
             VALUES (?, ?, NULL, ?, ?, 1, NOW())',
            [$pid, $flagId, $optionId, '']
        );
    }

    private function mergeService(): PatientMergeService
    {
        return new PatientMergeService(
            EventAuditLogger::getInstance(),
            new Session(new MockArraySessionStorage()),
            new NullLogger(),
            new DuplicatePatientService(ServiceContainer::getClock()),
            sys_get_temp_dir() . '/openemr-merge-test-documents',
        );
    }

    private function createPatient(): int
    {
        $result = QueryUtils::querySingleRow('SELECT IFNULL(MAX(pid), 0) + 1 AS next_pid FROM patient_data');
        self::assertIsArray($result);
        self::assertIsNumeric($result['next_pid'] ?? null);
        $pid = (int) $result['next_pid'];

        $uuid = (new UuidRegistry(['table_name' => 'patient_data']))->createUuid();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO patient_data (pid, uuid, pubpid, fname, lname, DOB, sex, ss, dupscore)"
            . " VALUES (?, ?, ?, 'Flags', 'MergeTest', '1975-04-04', 'Female', '123-45-6789', ?)",
            [$pid, $uuid, 'test-merge-' . uniqid(), DuplicatePatientService::SCORE_UNIQUE]
        );

        $this->createdPids[] = $pid;
        $this->createdUuids[] = $uuid;

        return $pid;
    }
}
