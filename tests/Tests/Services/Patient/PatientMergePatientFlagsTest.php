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

final class PatientMergePatientFlagsTest extends TestCase
{
    private const TITLE_PREFIX = 'MergeTestFlag ';

    /** @var array<string, int> flag name => patient_flag_definition.id */
    private array $flags = [];

    /** @var array<int, int> answer number => patient_flag_option.id */
    private array $options = [];

    /** @var list<int> */
    private array $createdPids = [];

    /**
     * Flags A, B and C, with answers 1 and 2 on A, 3 and 4 on B and 5 on C. The foreign keys need
     * real rows.
     */
    protected function setUp(): void
    {
        $answers = ['A' => [1, 2], 'B' => [3, 4], 'C' => [5]];
        foreach ($answers as $name => $numbers) {
            $this->flags[$name] = QueryUtils::sqlInsert(
                'INSERT INTO `patient_flag_definition` (`title`, `abbreviation`) VALUES (?, ?)',
                [self::TITLE_PREFIX . $name, $name]
            );
            foreach ($numbers as $number) {
                $this->options[$number] = QueryUtils::sqlInsert(
                    'INSERT INTO `patient_flag_option` (`flag_definition_id`, `title`) VALUES (?, ?)',
                    [$this->flags[$name], 'Answer ' . $number]
                );
            }
        }
    }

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
        foreach ($this->flags as $flagId) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `patient_flag` WHERE `flag_definition_id` = ?', [$flagId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `patient_flag_history` WHERE `flag_definition_id` = ?', [$flagId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `patient_flag_option` WHERE `flag_definition_id` = ?', [$flagId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `patient_flag_definition` WHERE `id` = ?', [$flagId]);
        }
        $this->createdPids = [];
        $this->createdUuids = [];
        $this->flags = [];
        $this->options = [];
    }

    #[Test]
    public function theNewerAnswerWinsForEachFlagBothChartsHave(): void
    {
        $targetPid = $this->createPatient();
        $sourcePid = $this->createPatient();

        // Flag A: the source's answer is newer, so it replaces the target's.
        $this->addFlag($targetPid, 'A', 1, '2026-01-01 08:00:00');
        $this->addFlag($sourcePid, 'A', 2, '2026-02-01 08:00:00');
        // Flag B: the target's answer is newer, so it stays.
        $this->addFlag($targetPid, 'B', 3, '2026-02-01 08:00:00');
        $this->addFlag($sourcePid, 'B', 4, '2026-01-01 08:00:00');
        // Flag C: only the source answered it, so it moves across.
        $this->addFlag($sourcePid, 'C', 5, '2026-01-15 08:00:00');
        $this->addHistory($sourcePid, 'A', 2, '2026-02-01 08:00:00');
        $this->addHistory($targetPid, 'A', 1, '2026-01-01 08:00:00');

        $result = $this->mergeService()->merge(new PatientMergeRequest(
            targetPid: $targetPid,
            sourcePid: $sourcePid,
            skipIdentityChecks: true,
        ));

        self::assertTrue($result->successful, 'merge reported: ' . ($result->errorMessage ?? ''));
        self::assertSame(['A' => 2, 'B' => 3, 'C' => 5], $this->answers($targetPid));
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
        $this->addHistory($sourcePid, 'A', 1, '2026-01-01 08:00:00');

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

    #[Test]
    public function anAnswerTheTargetClearedLaterStaysCleared(): void
    {
        $targetPid = $this->createPatient();
        $sourcePid = $this->createPatient();
        // Flag A: the target set it, then cleared it after the source's answer was set.
        $this->addHistory($targetPid, 'A', 1, '2026-01-01 08:00:00');
        $this->addHistory($targetPid, 'A', null, '2026-03-01 08:00:00');
        $this->addFlag($sourcePid, 'A', 2, '2026-02-01 08:00:00');
        // Flag B: the target cleared it before the source's answer was set, so the source's moves across.
        $this->addHistory($targetPid, 'B', 3, '2026-01-01 08:00:00');
        $this->addHistory($targetPid, 'B', null, '2026-01-15 08:00:00');
        $this->addFlag($sourcePid, 'B', 4, '2026-02-01 08:00:00');
        // Flag C: the target cleared it, then set it again, so the newer-answer rule applies as usual.
        $this->addHistory($targetPid, 'C', null, '2026-03-01 08:00:00');
        $this->addHistory($targetPid, 'C', 5, '2026-03-02 08:00:00');
        $this->addFlag($targetPid, 'C', 5, '2026-03-02 08:00:00');
        $this->addFlag($sourcePid, 'C', 5, '2026-02-01 08:00:00');

        $result = $this->mergeService()->merge(new PatientMergeRequest(
            targetPid: $targetPid,
            sourcePid: $sourcePid,
            skipIdentityChecks: true,
        ));

        self::assertTrue($result->successful, 'merge reported: ' . ($result->errorMessage ?? ''));
        self::assertSame(['B' => 4, 'C' => 5], $this->answers($targetPid));
        self::assertSame([], $this->answers($sourcePid), 'no source flags are left behind');
    }

    #[Test]
    public function anAnswerTheSourceClearedLaterIsClearedOnTheTarget(): void
    {
        $targetPid = $this->createPatient();
        $firstSourcePid = $this->createPatient();
        $secondSourcePid = $this->createPatient();
        // The target answered at t1; the first source only has a clear, at t3.
        $this->addFlag($targetPid, 'A', 1, '2026-01-01 08:00:00');
        $this->addHistory($targetPid, 'A', 1, '2026-01-01 08:00:00');
        $this->addHistory($firstSourcePid, 'A', 2, '2025-12-01 08:00:00');
        $this->addHistory($firstSourcePid, 'A', null, '2026-03-01 08:00:00');
        // Flag B: the source's clear is older than the target's answer, so the answer stays.
        $this->addFlag($targetPid, 'B', 3, '2026-02-01 08:00:00');
        $this->addHistory($firstSourcePid, 'B', null, '2026-01-15 08:00:00');

        $first = $this->mergeService()->merge(new PatientMergeRequest(
            targetPid: $targetPid,
            sourcePid: $firstSourcePid,
            skipIdentityChecks: true,
        ));

        self::assertTrue($first->successful, 'merge reported: ' . ($first->errorMessage ?? ''));
        self::assertSame(['B' => 3], $this->answers($targetPid));

        // A later merge brings an answer set at t2, before the t3 clear: the flag stays cleared.
        $this->addFlag($secondSourcePid, 'A', 2, '2026-02-01 08:00:00');
        $this->addHistory($secondSourcePid, 'A', 2, '2026-02-01 08:00:00');

        $second = $this->mergeService()->merge(new PatientMergeRequest(
            targetPid: $targetPid,
            sourcePid: $secondSourcePid,
            skipIdentityChecks: true,
        ));

        self::assertTrue($second->successful, 'merge reported: ' . ($second->errorMessage ?? ''));
        self::assertSame(['B' => 3], $this->answers($targetPid));
    }

    /**
     * @return array<string, int> flag name => answer number
     */
    private function answers(int $pid): array
    {
        $flagNames = array_flip($this->flags);
        $answerNumbers = array_flip($this->options);
        $answers = [];
        foreach (QueryUtils::fetchRecords('SELECT `flag_definition_id`, `flag_option_id` FROM `patient_flag` WHERE `pid` = ?', [$pid]) as $row) {
            self::assertIsNumeric($row['flag_definition_id'] ?? null);
            self::assertIsNumeric($row['flag_option_id'] ?? null);
            $answers[$flagNames[(int) $row['flag_definition_id']]] = $answerNumbers[(int) $row['flag_option_id']];
        }
        ksort($answers);

        return $answers;
    }

    private function addFlag(int $pid, string $flag, int $answer, string $updatedAt): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `patient_flag` (`pid`, `flag_definition_id`, `flag_option_id`, `note`, `updated_by`, `updated_at`)
             VALUES (?, ?, ?, ?, 1, ?)',
            [$pid, $this->flags[$flag], $this->options[$answer], '', $updatedAt]
        );
    }

    /**
     * @param ?int $answer the answer set, or null when the flag was cleared
     */
    private function addHistory(int $pid, string $flag, ?int $answer, string $changedAt): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `patient_flag_history` (`pid`, `flag_definition_id`, `old_option_id`, `new_option_id`, `note`, `changed_by`, `changed_at`)
             VALUES (?, ?, NULL, ?, ?, 1, ?)',
            [$pid, $this->flags[$flag], $answer === null ? null : $this->options[$answer], '', $changedAt]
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
