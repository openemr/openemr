<?php

/**
 * The portal message and patient flag task sources against the database: a patient's message is
 * found for the staff member it went to and closes once read or deleted; a flag answer ticked to
 * open a task is found once, not again while its task is open, and closes when the answer
 * changes; an answer about to lapse is found for renewal and closes once set again.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Task;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\TaskService;
use OpenEMR\Task\TaskAutoReason;
use OpenEMR\Task\TaskFlagAnswerChoice;
use OpenEMR\Task\TaskFlagDetails;
use OpenEMR\Task\TaskRepository;
use OpenEMR\Task\TaskSourceKind;
use OpenEMR\Task\TaskSourceRecord;
use OpenEMR\Task\TaskSourceRepository;
use OpenEMR\Task\TaskSourceSetup;
use OpenEMR\Task\TaskStatus;
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TaskMessageFlagSourceTest extends TestCase
{
    private const PORTAL_USER = 'task-source-test-portal';

    /** A staff member who has left: an inactive user. */
    private const LEFT_USER = 'task-test-left';

    private FixtureManager $fixtures;

    private TaskSourceRepository $sources;

    private int $pid;

    private int $adminId;

    /** @var list<array<mixed>> the task_source rows before the test, put back after */
    private array $saved = [];

    /** @var list<int> the answers that opened a task before the test, put back after */
    private array $savedAnswers = [];

    /** @var list<int> */
    private array $mail = [];

    /** @var list<int> */
    private array $definitions = [];

    /** @var list<string> */
    private array $tasks = [];

    /**
     * A patient with a portal account, the admin's id, and the sources and ticked answers as they
     * were, to put back after.
     */
    protected function setUp(): void
    {
        $this->fixtures = new FixtureManager();
        $this->fixtures->installPatientFixtures();
        $fixture = $this->fixtures->getPatientFixtures()[0];
        self::assertIsArray($fixture);
        $pid = QueryUtils::fetchSingleValue('SELECT pid FROM patient_data WHERE pubpid = ?', 'pid', [$fixture['pubpid']]);
        self::assertIsNumeric($pid);
        $this->pid = (int)$pid;
        $admin = QueryUtils::fetchSingleValue("SELECT id FROM users WHERE username = 'admin'", 'id');
        self::assertIsNumeric($admin);
        $this->adminId = (int)$admin;
        $this->saved = QueryUtils::fetchRecords('SELECT source, enabled, queue, last_id, prev_id, lead_days FROM task_source');
        $this->savedAnswers = array_map(
            static fn(array $row): int => is_numeric($row['option_id'] ?? null) ? (int)$row['option_id'] : 0,
            QueryUtils::fetchRecords('SELECT option_id FROM task_flag_answer')
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_access_onsite WHERE pid = ? OR portal_username = ?', [$this->pid, self::PORTAL_USER]);
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO patient_access_onsite (pid, portal_username, portal_login_username) VALUES (?, ?, ?)',
            [$this->pid, self::PORTAL_USER, self::PORTAL_USER]
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE username = ?', [self::LEFT_USER]);
        QueryUtils::sqlStatementThrowException('INSERT INTO users (username, active, authorized) VALUES (?, 0, 0)', [self::LEFT_USER]);
        $this->sources = new TaskSourceRepository(new TaskRepository());
    }

    /** Removes what the test made and puts the sources and ticked answers back as they were. */
    protected function tearDown(): void
    {
        foreach ($this->tasks as $uuid) {
            $bytes = UuidRegistry::uuidToBytes($uuid);
            QueryUtils::sqlStatementThrowException('DELETE n FROM task_note AS n JOIN task AS t ON t.id = n.task_id WHERE t.uuid = ?', [$bytes]);
            QueryUtils::sqlStatementThrowException('DELETE FROM task WHERE uuid = ?', [$bytes]);
        }
        foreach ($this->mail as $id) {
            QueryUtils::sqlStatementThrowException('DELETE FROM onsite_mail WHERE id = ?', [$id]);
        }
        foreach ($this->definitions as $definition) {
            QueryUtils::sqlStatementThrowException('DELETE FROM patient_flag_history WHERE flag_definition_id = ?', [$definition]);
            QueryUtils::sqlStatementThrowException('DELETE FROM patient_flag WHERE flag_definition_id = ?', [$definition]);
            QueryUtils::sqlStatementThrowException(
                'DELETE a FROM task_flag_answer AS a JOIN patient_flag_option AS o ON o.id = a.option_id WHERE o.flag_definition_id = ?',
                [$definition]
            );
            QueryUtils::sqlStatementThrowException('DELETE FROM patient_flag_option WHERE flag_definition_id = ?', [$definition]);
            QueryUtils::sqlStatementThrowException('DELETE FROM patient_flag_definition WHERE id = ?', [$definition]);
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_access_onsite WHERE portal_username = ?', [self::PORTAL_USER]);
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE username = ?', [self::LEFT_USER]);
        foreach ($this->savedAnswers as $optionId) {
            QueryUtils::sqlStatementThrowException('INSERT IGNORE INTO task_flag_answer (option_id) VALUES (?)', [$optionId]);
        }
        foreach ($this->saved as $row) {
            QueryUtils::sqlStatementThrowException(
                'UPDATE task_source SET enabled = ?, queue = ?, last_id = ?, prev_id = ?, lead_days = ? WHERE source = ?',
                [$row['enabled'], $row['queue'], $row['last_id'], $row['prev_id'], $row['lead_days'], $row['source']]
            );
        }
        $this->fixtures->removePatientFixtures();
    }

    /** A portal message row as the portal stores it; its id. */
    private function mail(string $owner, string $senderId, string $recipientId, string $title = 'Refill question'): int
    {
        $id = QueryUtils::sqlInsert(
            "INSERT INTO onsite_mail (date, owner, user, groupname, activity, authorized, title, body, sender_id, sender_name, recipient_id, recipient_name, message_status)
             VALUES (NOW(), ?, ?, 'Default', 1, 1, ?, 'Please call me', ?, 'Sender', ?, 'Recipient', 'New')",
            [$owner, $owner, $title, $senderId, $recipientId]
        );
        $this->mail[] = $id;
        return $id;
    }

    /**
     * A flag with two answers: Yes, which says what to do, and No; its id and the answers' ids.
     *
     * @return array{int, int, int}
     */
    private function flag(string $title, string $acoSpec = ''): array
    {
        $definition = QueryUtils::sqlInsert(
            "INSERT INTO patient_flag_definition (title, abbreviation, aco_spec, seq, active) VALUES (?, 'TST', ?, 9999, 1)",
            [$title, $acoSpec]
        );
        $this->definitions[] = $definition;
        $yes = QueryUtils::sqlInsert(
            "INSERT INTO patient_flag_option (flag_definition_id, title, seq, action_text, active) VALUES (?, 'Yes', 1, 'Book an interpreter for each visit', 1)",
            [$definition]
        );
        $no = QueryUtils::sqlInsert("INSERT INTO patient_flag_option (flag_definition_id, title, seq, active) VALUES (?, 'No', 2, 1)", [$definition]);
        return [$definition, $yes, $no];
    }

    /** Gives the patient an answer, as PatientFlagService::setFlag() stores it; the history row's id. */
    private function answer(int $definition, int $option, ?string $expiresAt = null): int
    {
        $old = QueryUtils::fetchSingleValue('SELECT flag_option_id FROM patient_flag WHERE pid = ? AND flag_definition_id = ?', 'flag_option_id', [$this->pid, $definition]);
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO patient_flag (pid, flag_definition_id, flag_option_id, updated_by, updated_at, expires_at) VALUES (?, ?, ?, ?, NOW(), ?)
             ON DUPLICATE KEY UPDATE flag_option_id = VALUES(flag_option_id), updated_at = NOW(), expires_at = VALUES(expires_at)',
            [$this->pid, $definition, $option, $this->adminId, $expiresAt]
        );
        return QueryUtils::sqlInsert(
            'INSERT INTO patient_flag_history (pid, flag_definition_id, old_option_id, new_option_id, changed_by, changed_at) VALUES (?, ?, ?, ?, ?, NOW())',
            [$this->pid, $definition, is_numeric($old) ? (int)$old : null, $option, $this->adminId]
        );
    }

    /** A task for a source key, as TaskManager::createFor() leaves it. */
    private function taskFor(string $key): string
    {
        $uuid = (new TaskService())->insert(['status' => 'requested', 'intent' => 'order', 'description' => 'Test', 'source' => $key], $this->pid, null);
        $this->tasks[] = $uuid;
        return $uuid;
    }

    /**
     * The records a source finds now, by key.
     *
     * @return array<string, TaskSourceRecord>
     */
    private function found(TaskSourceKind $kind): array
    {
        $found = [];
        foreach ($this->sources->newSourceRecords($kind, 1000) as $record) {
            $found[$record->key] = $record;
        }
        return $found;
    }

    /**
     * How each of a source's dealt-with tasks ends, by task uuid.
     *
     * @return array<string, array{TaskStatus, TaskAutoReason}>
     */
    private function ended(TaskSourceKind $kind): array
    {
        $ended = [];
        foreach ($this->sources->resolvedSourceTasks($kind, 1000) as $resolved) {
            $ended[$resolved['uuid']] = [$resolved['status'], $resolved['reason']];
        }
        return $ended;
    }

    /**
     * A message a patient sends is found for the staff member's own copy only, for that person, or
     * for the queue when they have left; the patient's copy, a staff member's message to the patient
     * and a message to someone who was never a user are not. Its task doesn't copy the subject.
     * Read, its task closes as handled; deleted, as deleted.
     */
    #[Test]
    public function aPatientsPortalMessageIsFoundForTheStaffMemberAndClosesOnceReadOrDeleted(): void
    {
        $this->sources->saveSourceSetup(new TaskSourceSetup(TaskSourceKind::PortalMessage, true, 'front_desk'));
        $this->mail(self::PORTAL_USER, self::PORTAL_USER, 'admin');
        $toStaff = $this->mail('admin', self::PORTAL_USER, 'admin');
        $this->mail('admin', 'admin', self::PORTAL_USER, 'Your results');
        $toLeft = $this->mail(self::LEFT_USER, self::PORTAL_USER, self::LEFT_USER, '');
        $this->mail('nobody-here', self::PORTAL_USER, 'nobody-here');
        $key = static fn(int $id): string => TaskSourceKind::PORTAL_MESSAGE_PREFIX . $id;

        $found = $this->found(TaskSourceKind::PortalMessage);
        self::assertSame([$key($toStaff), $key($toLeft)], array_keys($found), 'not to someone who was never a user');
        $record = $found[$key($toStaff)];
        self::assertSame([$this->pid, $this->adminId, $toStaff], [$record->patientId, $record->ownerUserId, $record->id]);
        self::assertSame('Read the portal message', $record->description, 'the subject stays in the mailbox');
        self::assertNull($found[$key($toLeft)]->ownerUserId, 'to a staff member who left: the queue');

        $read = $this->taskFor($key($toStaff));
        $deleted = $this->taskFor($key($toLeft));
        self::assertSame([], $this->found(TaskSourceKind::PortalMessage), 'found once');
        self::assertSame([], $this->ended(TaskSourceKind::PortalMessage), 'still New');

        QueryUtils::sqlStatementThrowException("UPDATE onsite_mail SET message_status = 'Read' WHERE id = ?", [$toStaff]);
        QueryUtils::sqlStatementThrowException('UPDATE onsite_mail SET deleted = 1 WHERE id = ?', [$toLeft]);
        self::assertEquals([
            $read => [TaskStatus::Completed, TaskAutoReason::MessageHandled],
            $deleted => [TaskStatus::Cancelled, TaskAutoReason::MessageDeleted],
        ], $this->ended(TaskSourceKind::PortalMessage));
        QueryUtils::sqlStatementThrowException('UPDATE onsite_mail SET deleted = 1 WHERE id = ?', [$toStaff]);
        self::assertEquals(
            ['status' => TaskStatus::Cancelled, 'reason' => TaskAutoReason::MessageDeleted],
            $this->sources->currentEnding(TaskSourceKind::PortalMessage, $read),
            'read, then deleted before the close: deleted'
        );
    }

    /**
     * patient_access_onsite.portal_username has no unique key. A message from a username two
     * patients share is found once, without a patient, rather than once per patient or for a guess.
     */
    #[Test]
    public function aMessageFromAUsernameTwoPatientsShareIsFoundOnceWithoutAPatient(): void
    {
        $fixture = $this->fixtures->getPatientFixtures()[1] ?? null;
        self::assertIsArray($fixture);
        $other = QueryUtils::fetchSingleValue('SELECT pid FROM patient_data WHERE pubpid = ?', 'pid', [$fixture['pubpid']]);
        self::assertIsNumeric($other);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_access_onsite WHERE pid = ?', [$other]);
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO patient_access_onsite (pid, portal_username, portal_login_username) VALUES (?, ?, ?)',
            [$other, self::PORTAL_USER, self::PORTAL_USER . '-other']
        );
        $this->sources->saveSourceSetup(new TaskSourceSetup(TaskSourceKind::PortalMessage, true, 'front_desk'));
        $toStaff = $this->mail('admin', self::PORTAL_USER, 'admin');

        $found = $this->found(TaskSourceKind::PortalMessage);

        self::assertSame([TaskSourceKind::PORTAL_MESSAGE_PREFIX . $toStaff], array_keys($found));
        self::assertNull($found[TaskSourceKind::PORTAL_MESSAGE_PREFIX . $toStaff]->patientId);
    }

    /**
     * An answer ticked to open a task is found once; the task names no flag, which is read when the
     * task is opened, with its ACO. Set again while its task is open, it isn't found again; changed
     * to another answer, its task closes, unless answered back before the close. A flag limited to
     * some users is never offered or found.
     */
    #[Test]
    public function aTickedFlagAnswerIsFoundOnceAndItsTaskClosesWhenTheAnswerChanges(): void
    {
        [$definition, $yes, $no] = $this->flag('Interpreter needed (test)');
        [$restricted, $restrictedYes] = $this->flag('Restricted (test)', 'patients|sensitivities');
        $offered = array_map(static fn(TaskFlagAnswerChoice $c): int => $c->optionId, $this->sources->flagAnswerChoices());
        self::assertContains($yes, $offered);
        self::assertNotContains($restrictedYes, $offered, 'a flag limited to some users is not offered');

        $this->sources->saveSourceSetup(new TaskSourceSetup(TaskSourceKind::PatientFlag, true, 'nursing', 14), [$yes, $restrictedYes]);
        self::assertFalse(QueryUtils::fetchSingleValue('SELECT option_id FROM task_flag_answer WHERE option_id = ?', 'option_id', [$restrictedYes]) !== null, 'an answer not offered is not saved');
        QueryUtils::sqlStatementThrowException('INSERT IGNORE INTO task_flag_answer (option_id) VALUES (?)', [$restrictedYes]);
        self::assertTrue(array_find($this->sources->flagAnswerChoices(), static fn(TaskFlagAnswerChoice $c): bool => $c->optionId === $yes)?->opensTask === true);

        $this->answer($restricted, $restrictedYes);
        $first = $this->answer($definition, $yes);
        $found = $this->found(TaskSourceKind::PatientFlag);
        $key = TaskSourceKind::FLAG_PREFIX . $first;
        self::assertSame([$key], array_keys($found), 'the restricted flag opens nothing');
        self::assertSame('Follow up on a patient flag', $found[$key]->description, 'the flag is not copied into the task');
        self::assertSame($key, $this->sources->flagAnswerRecord($this->pid, $definition)?->key, 'the same task when told of the change');
        self::assertEquals(
            new TaskFlagDetails('Interpreter needed (test)', 'Yes', 'Book an interpreter for each visit', ''),
            $this->sources->flagForTask($key)
        );
        QueryUtils::sqlStatementThrowException('UPDATE patient_flag_definition SET aco_spec = ? WHERE id = ?', ['patients|sensitivities', $definition]);
        self::assertSame('patients|sensitivities', $this->sources->flagForTask($key)?->acoSpec, 'limited since: its ACO now, for the panel to check');
        QueryUtils::sqlStatementThrowException("UPDATE patient_flag_definition SET aco_spec = '' WHERE id = ?", [$definition]);
        self::assertNull($this->sources->flagForTask('core/flag:0'));
        self::assertNull($this->sources->flagForTask('lab:12'), 'not a flag task');

        $task = $this->taskFor($key);
        $this->answer($definition, $yes);
        self::assertSame([], $this->found(TaskSourceKind::PatientFlag), 'set again while its task is open');
        self::assertNull($this->sources->flagAnswerRecord($this->pid, $definition));
        self::assertSame([], $this->ended(TaskSourceKind::PatientFlag));

        $this->answer($definition, $no);
        self::assertSame([], $this->found(TaskSourceKind::PatientFlag), 'No is not ticked');
        self::assertEquals([$task => [TaskStatus::Cancelled, TaskAutoReason::FlagChanged]], $this->ended(TaskSourceKind::PatientFlag));
        self::assertEquals(['status' => TaskStatus::Cancelled, 'reason' => TaskAutoReason::FlagChanged], $this->sources->currentEnding(TaskSourceKind::PatientFlag, $task));
        self::assertEquals(
            [['uuid' => $task, 'status' => TaskStatus::Cancelled, 'reason' => TaskAutoReason::FlagChanged]],
            $this->sources->resolvedFlagTasksFor($this->pid),
            'what a flag change for this patient closes'
        );
        self::assertSame([], $this->sources->resolvedFlagTasksFor($this->pid + 1000000), "another patient's change closes none of this one's");

        $this->answer($definition, $yes);
        self::assertNull($this->sources->currentEnding(TaskSourceKind::PatientFlag, $task), 'answered back before the close: it stays open');
    }

    /** A ticked answer since retired opens no task, though it stays ticked where no one can see it. */
    #[Test]
    public function aRetiredAnswerOpensNoTask(): void
    {
        [$definition, $yes] = $this->flag('Retired answer (test)');
        $this->sources->saveSourceSetup(new TaskSourceSetup(TaskSourceKind::PatientFlag, true, 'nursing', 14), [$yes]);
        QueryUtils::sqlStatementThrowException('UPDATE patient_flag_option SET active = 0 WHERE id = ?', [$yes]);

        $this->answer($definition, $yes);

        self::assertSame([], $this->found(TaskSourceKind::PatientFlag));
        self::assertNull($this->sources->flagAnswerRecord($this->pid, $definition));
    }

    /**
     * An answer lapsing within the days ahead is found to renew, keyed by its lapse date; set again
     * to a later date, its task closes as renewed, and answered with no lapse date or cleared, as
     * changed.
     */
    #[Test]
    public function anAnswerAboutToLapseIsFoundForRenewalAndClosesOnceSetAgain(): void
    {
        [$definition, $yes] = $this->flag('Consent on file (test)');
        $this->answer($definition, $yes, date('Y-m-d 12:00:00', strtotime('+5 days')));
        $flagId = QueryUtils::fetchSingleValue('SELECT id FROM patient_flag WHERE pid = ? AND flag_definition_id = ?', 'id', [$this->pid, $definition]);
        self::assertIsNumeric($flagId);
        $key = TaskSourceKind::FLAG_RENEW_PREFIX . $flagId . ':' . date('Ymd120000', strtotime('+5 days'));

        $renewals = static fn(int $days, TaskSourceRepository $sources): array => array_map(
            static fn(TaskSourceRecord $r): string => $r->key,
            array_values(array_filter($sources->flagRenewals($days, 1000), static fn(TaskSourceRecord $r): bool => str_starts_with($r->key, TaskSourceKind::FLAG_RENEW_PREFIX . $flagId . ':')))
        );
        self::assertSame([], $renewals(3, $this->sources), 'not within 3 days');
        self::assertSame([$key], $renewals(14, $this->sources));
        self::assertSame('Renew a patient flag', $this->sources->flagRenewals(14, 1000)[0]->description);
        self::assertSame(date('Y-m-d 12:00:00', strtotime('+5 days')), $this->sources->flagForTask($key)?->expiresAt?->format('Y-m-d H:i:s'));

        $renew = $this->taskFor($key);
        self::assertSame([], $renewals(14, $this->sources), 'found once');
        self::assertSame([], $this->ended(TaskSourceKind::PatientFlag));

        $this->answer($definition, $yes, date('Y-m-d 12:00:00', strtotime('+200 days')));
        self::assertEquals([$renew => [TaskStatus::Completed, TaskAutoReason::FlagRenewed]], $this->ended(TaskSourceKind::PatientFlag));
        self::assertEquals(['status' => TaskStatus::Completed, 'reason' => TaskAutoReason::FlagRenewed], $this->sources->currentEnding(TaskSourceKind::PatientFlag, $renew));

        QueryUtils::sqlStatementThrowException('UPDATE patient_flag SET expires_at = ? WHERE id = ?', [date('Y-m-d 12:00:00', strtotime('+5 days')), $flagId]);
        self::assertSame([], $this->ended(TaskSourceKind::PatientFlag), 'back on its date');
        QueryUtils::sqlStatementThrowException('UPDATE patient_flag SET expires_at = NULL WHERE id = ?', [$flagId]);
        self::assertEquals([$renew => [TaskStatus::Cancelled, TaskAutoReason::FlagChanged]], $this->ended(TaskSourceKind::PatientFlag), 'no lapse date: not renewed');
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_flag WHERE id = ?', [$flagId]);
        self::assertEquals([$renew => [TaskStatus::Cancelled, TaskAutoReason::FlagChanged]], $this->ended(TaskSourceKind::PatientFlag));
        self::assertEquals(['status' => TaskStatus::Cancelled, 'reason' => TaskAutoReason::FlagChanged], $this->sources->currentEnding(TaskSourceKind::PatientFlag, $renew), 'cleared: changed, not renewed');
    }

    /** Days ahead are kept for patient flags only, and refused out of range. */
    #[Test]
    public function daysAheadAreKeptForPatientFlags(): void
    {
        $this->sources->saveSourceSetup(new TaskSourceSetup(TaskSourceKind::PatientFlag, false, 'nursing', 30));
        $this->sources->saveSourceSetup(new TaskSourceSetup(TaskSourceKind::PortalMessage, false, 'front_desk', 30));
        $setups = [];
        foreach ($this->sources->sourceSetups() as $setup) {
            $setups[$setup->kind->value] = $setup->leadDays;
        }
        self::assertSame(['result' => null, 'patient-request' => null, 'portal-message' => null, 'patient-flag' => 30], $setups);

        $this->expectException(\DomainException::class);
        $this->sources->saveSourceSetup(new TaskSourceSetup(TaskSourceKind::PatientFlag, false, 'nursing', TaskSourceSetup::MAX_LEAD_DAYS + 1));
    }
}
