<?php

/**
 * The automatic task sources against the database: turning one on starts after what is there,
 * new results and patients' requests are found once, and their tasks are found once the result is
 * reviewed or the request decided.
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
use OpenEMR\Task\TaskPriority;
use OpenEMR\Task\TaskRepository;
use OpenEMR\Task\TaskSourceKind;
use OpenEMR\Task\TaskSourceRecord;
use OpenEMR\Task\TaskSourceRepository;
use OpenEMR\Task\TaskSourceSetup;
use OpenEMR\Task\TaskStatus;
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TaskSourceRepositoryTest extends TestCase
{
    private FixtureManager $fixtures;

    private TaskSourceRepository $sources;

    private int $pid;

    /** @var list<array<mixed>> the task_source rows before the test, put back after */
    private array $saved = [];

    /** @var list<int> */
    private array $orders = [];

    /** @var list<int> */
    private array $requests = [];

    /** @var list<string> */
    private array $tasks = [];

    protected function setUp(): void
    {
        $this->fixtures = new FixtureManager();
        $this->fixtures->installPatientFixtures();
        $fixture = $this->fixtures->getPatientFixtures()[0];
        self::assertIsArray($fixture);
        $pid = QueryUtils::fetchSingleValue('SELECT pid FROM patient_data WHERE pubpid = ?', 'pid', [$fixture['pubpid']]);
        self::assertIsNumeric($pid);
        $this->pid = (int)$pid;
        $this->saved = QueryUtils::fetchRecords('SELECT source, enabled, queue, last_id, prev_id FROM task_source');
        $this->sources = new TaskSourceRepository(new TaskRepository());
    }

    /** Removes what the test made and puts the sources back as they were. */
    protected function tearDown(): void
    {
        foreach ($this->tasks as $uuid) {
            $bytes = UuidRegistry::uuidToBytes($uuid);
            QueryUtils::sqlStatementThrowException('DELETE n FROM task_note AS n JOIN task AS t ON t.id = n.task_id WHERE t.uuid = ?', [$bytes]);
            QueryUtils::sqlStatementThrowException('DELETE FROM task WHERE uuid = ?', [$bytes]);
        }
        foreach ($this->orders as $order) {
            QueryUtils::sqlStatementThrowException(
                'DELETE r FROM procedure_result AS r JOIN procedure_report AS pr ON r.procedure_report_id = pr.procedure_report_id WHERE pr.procedure_order_id = ?',
                [$order]
            );
            QueryUtils::sqlStatementThrowException('DELETE FROM procedure_report WHERE procedure_order_id = ?', [$order]);
            QueryUtils::sqlStatementThrowException('DELETE FROM procedure_order_code WHERE procedure_order_id = ?', [$order]);
            QueryUtils::sqlStatementThrowException('DELETE FROM procedure_order WHERE procedure_order_id = ?', [$order]);
        }
        foreach ($this->requests as $request) {
            QueryUtils::sqlStatementThrowException('DELETE FROM patient_review_request WHERE id = ?', [$request]);
        }
        foreach ($this->saved as $row) {
            QueryUtils::sqlStatementThrowException(
                'UPDATE task_source SET enabled = ?, queue = ?, last_id = ?, prev_id = ? WHERE source = ?',
                [$row['enabled'], $row['queue'], $row['last_id'], $row['prev_id'], $row['source']]
            );
        }
        $this->fixtures->removePatientFixtures();
    }

    /** A result for the patient, ordered by the admin unless another provider is named, with one value; its report id. */
    private function newResult(string $abnormal, int $providerId = 1): int
    {
        $order = QueryUtils::sqlInsert('INSERT INTO procedure_order (provider_id, patient_id) VALUES (?, ?)', [$providerId, $this->pid]);
        $this->orders[] = $order;
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO procedure_order_code (procedure_order_id, procedure_order_seq, procedure_code, procedure_name) VALUES (?, 1, '58410-2', 'CBC panel')",
            [$order]
        );
        $report = QueryUtils::sqlInsert('INSERT INTO procedure_report (procedure_order_id, procedure_order_seq) VALUES (?, 1)', [$order]);
        QueryUtils::sqlStatementThrowException('INSERT INTO procedure_result (procedure_report_id, abnormal) VALUES (?, ?)', [$report, $abnormal]);
        return $report;
    }

    /** A pending request from the patient; its id. */
    private function request(string $type, string $summary): int
    {
        $id = QueryUtils::sqlInsert(
            "INSERT INTO patient_review_request (uuid, pid, type, status, summary, created_at, updated_at) VALUES (?, ?, ?, 'pending', ?, NOW(), NOW())",
            [random_bytes(16), $this->pid, $type, $summary]
        );
        $this->requests[] = $id;
        return $id;
    }

    /**
     * A task for a source key, as TaskManager::createFor() leaves it.
     *
     * @param array<string, ?string> $fields
     */
    private function taskFor(string $key, array $fields = []): string
    {
        $uuid = (new TaskService())->insert($fields + ['status' => 'requested', 'intent' => 'order', 'description' => 'Review', 'source' => $key], $this->pid, null);
        $this->tasks[] = $uuid;
        return $uuid;
    }

    /**
     * @param list<TaskSourceRecord> $records
     * @return list<TaskSourceRecord>
     */
    private function mine(array $records, string $prefix, int ...$ids): array
    {
        return array_values(array_filter($records, static fn(TaskSourceRecord $r): bool => in_array($r->key, array_map(static fn(int $id): string => $prefix . $id, $ids), true)));
    }

    /** Turned on, a source starts after what is there; a new abnormal result is found for its ordering provider, urgent. */
    #[Test]
    public function turnedOnAResultSourceFindsOnlyNewResults(): void
    {
        $before = $this->newResult('');
        $this->sources->saveSourceSetup(new TaskSourceSetup(TaskSourceKind::Result, false, null));
        $this->sources->saveSourceSetup(new TaskSourceSetup(TaskSourceKind::Result, true, 'providers'));
        $after = $this->newResult('high');

        $found = $this->mine($this->sources->newSourceRecords(TaskSourceKind::Result, 500), 'result:', $before, $after);
        self::assertCount(1, $found, 'the result from before it was turned on is passed over');
        self::assertSame(["result:$after", $this->pid, 1, 'CBC panel', TaskPriority::Urgent, 'DiagnosticReport'], [
            $found[0]->key, $found[0]->patientId, $found[0]->ownerUserId, $found[0]->description, $found[0]->priority, $found[0]->focusType,
        ]);
        self::assertNotNull($found[0]->focusUuid, 'a report without a uuid is given one');

        $this->sources->advanceSource(TaskSourceKind::Result, $after);
        self::assertCount(1, $this->mine($this->sources->newSourceRecords(TaskSourceKind::Result, 500), 'result:', $after), 'read once more on the next sweep');
        $this->taskFor("result:$after");
        self::assertSame([], $this->mine($this->sources->newSourceRecords(TaskSourceKind::Result, 500), 'result:', $after), 'not once it has its task');
        $this->sources->advanceSource(TaskSourceKind::Result, 0);
        $this->sources->advanceSource(TaskSourceKind::Result, 0);
        QueryUtils::sqlStatementThrowException('DELETE FROM task WHERE source = ?', ["result:$after"]);
        self::assertSame([], $this->mine($this->sources->newSourceRecords(TaskSourceKind::Result, 500), 'result:', $after), 'nor two sweeps on');
        $setup = array_values(array_filter($this->sources->sourceSetups(), static fn(TaskSourceSetup $s): bool => $s->kind === TaskSourceKind::Result))[0];
        self::assertEquals(new TaskSourceSetup(TaskSourceKind::Result, true, 'providers'), $setup);
    }

    /**
     * A result committed after a higher one was read (two overlapping saves) is found by the next
     * sweep, though the cursor is already past it; the one read before isn't offered again.
     */
    #[Test]
    public function aResultCommittedLateIsFoundByTheNextSweep(): void
    {
        $this->sources->saveSourceSetup(new TaskSourceSetup(TaskSourceKind::Result, false, null));
        $this->sources->saveSourceSetup(new TaskSourceSetup(TaskSourceKind::Result, true, 'providers'));
        $late = $this->newResult('');
        // Not yet committed when the sweep read: it is held back from the result after it.
        QueryUtils::sqlStatementThrowException("UPDATE procedure_report SET review_status = 'pending' WHERE procedure_report_id = ?", [$late]);
        $read = $this->newResult('');

        self::assertCount(1, $this->mine($this->sources->newSourceRecords(TaskSourceKind::Result, 500), 'result:', $late, $read));
        $this->taskFor("result:$read");
        $this->sources->advanceSource(TaskSourceKind::Result, $read);

        QueryUtils::sqlStatementThrowException("UPDATE procedure_report SET review_status = 'received' WHERE procedure_report_id = ?", [$late]);
        $found = $this->mine($this->sources->newSourceRecords(TaskSourceKind::Result, 500), 'result:', $late, $read);
        self::assertSame(["result:$late"], array_map(static fn(TaskSourceRecord $r): string => $r->key, $found));

        // A sweep that stopped part way (its queue retired) leaves it to be read again.
        $this->sources->advanceSource(TaskSourceKind::Result, $read, false);
        $found = $this->mine($this->sources->newSourceRecords(TaskSourceKind::Result, 500), 'result:', $late, $read);
        self::assertSame(["result:$late"], array_map(static fn(TaskSourceRecord $r): string => $r->key, $found), 'kept by a stopped sweep');
    }

    /** A result's task is found once the result is marked reviewed. */
    #[Test]
    public function aReviewedResultsTaskIsFoundToClose(): void
    {
        $report = $this->newResult('');
        $uuid = $this->taskFor("result:$report");
        self::assertSame($uuid, $this->sources->taskForSource("result:$report"));
        $resolved = fn(): array => array_values(array_filter(
            $this->sources->resolvedSourceTasks(TaskSourceKind::Result, 500),
            static fn(array $r): bool => $r['uuid'] === $uuid
        ));

        self::assertSame([], $resolved());
        QueryUtils::sqlStatementThrowException("UPDATE procedure_report SET review_status = 'reviewed' WHERE procedure_report_id = ?", [$report]);
        self::assertSame([['uuid' => $uuid, 'status' => TaskStatus::Completed, 'reason' => TaskAutoReason::ResultReviewed]], $resolved());
    }

    /** A patient's request is keyed by where staff review it, and its task closes as the request is decided or withdrawn. */
    #[Test]
    public function patientRequestsAreKeyedByWhereTheyAreReviewed(): void
    {
        QueryUtils::sqlStatementThrowException("UPDATE task_source SET last_id = 0, prev_id = 0 WHERE source = 'patient-request'");
        $app = $this->request('fhir-write', 'Blood pressure reading');
        $portal = $this->request('profile', '');

        $keys = array_map(
            static fn(TaskSourceRecord $r): string => $r->key . '=' . $r->description,
            array_values(array_filter(
                $this->sources->newSourceRecords(TaskSourceKind::PatientRequest, 5000),
                static fn(TaskSourceRecord $r): bool => in_array($r->id, [$app, $portal], true)
            ))
        );
        self::assertSame(["app-request:$app=Blood pressure reading", "portal-request:$portal=profile"], $keys);

        $appTask = $this->taskFor("app-request:$app");
        $portalTask = $this->taskFor("portal-request:$portal");
        QueryUtils::sqlStatementThrowException("UPDATE patient_review_request SET status = 'denied' WHERE id = ?", [$app]);
        QueryUtils::sqlStatementThrowException("UPDATE patient_review_request SET status = 'cancelled' WHERE id = ?", [$portal]);
        $resolved = array_values(array_filter(
            $this->sources->resolvedSourceTasks(TaskSourceKind::PatientRequest, 500),
            static fn(array $r): bool => in_array($r['uuid'], [$appTask, $portalTask], true)
        ));
        self::assertSame([
            ['uuid' => $appTask, 'status' => TaskStatus::Completed, 'reason' => TaskAutoReason::RequestDecided],
            ['uuid' => $portalTask, 'status' => TaskStatus::Cancelled, 'reason' => TaskAutoReason::RequestCancelled],
        ], $resolved);
    }

    /** An address book entry is an active users row no one signs in as: its result waits in the queue. */
    #[Test]
    public function aResultOrderedByAnAddressBookEntryHasNoOwner(): void
    {
        QueryUtils::sqlStatementThrowException("INSERT INTO users (username, fname, lname, active, abook_type) VALUES ('', 'Outside', 'Doctor', 1, 'spe')");
        $entry = QueryUtils::fetchSingleValue("SELECT id FROM users WHERE username = '' AND lname = 'Doctor' AND fname = 'Outside' ORDER BY id DESC", 'id');
        self::assertIsNumeric($entry);
        try {
            $this->sources->saveSourceSetup(new TaskSourceSetup(TaskSourceKind::Result, false, 'providers'));
            $this->sources->saveSourceSetup(new TaskSourceSetup(TaskSourceKind::Result, true, 'providers'));
            $report = $this->newResult('', (int)$entry);
            $found = $this->mine($this->sources->newSourceRecords(TaskSourceKind::Result, 500), 'result:', $report);
            self::assertCount(1, $found);
            self::assertNull($found[0]->ownerUserId);
        } finally {
            QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE id = ?', [(int)$entry]);
        }
    }

    /** Turned on, a source needs a queue for the tasks no one in particular gets. */
    #[Test]
    public function aSourceTurnedOnNeedsAQueue(): void
    {
        $this->expectException(\DomainException::class);
        $this->sources->saveSourceSetup(new TaskSourceSetup(TaskSourceKind::PatientRequest, true, null));
    }

    /** A task owned outside the practice isn't OpenEMR's to close, so it doesn't take up the batch. */
    #[Test]
    public function tasksOwnedOutsideThePracticeAreNotOfferedToClose(): void
    {
        $report = $this->newResult('');
        $outside = $this->taskFor("result:$report", ['owner_type' => 'Organization', 'owner_uuid' => '95e8d830-3068-48cf-930a-2fefb18c2bcf']);
        QueryUtils::sqlStatementThrowException("UPDATE procedure_report SET review_status = 'reviewed' WHERE procedure_report_id = ?", [$report]);

        $uuids = array_column($this->sources->resolvedSourceTasks(TaskSourceKind::Result, 500), 'uuid');
        self::assertNotContains($outside, $uuids);
    }

    /** A routine result task is found once its result has an abnormal value, which may arrive after the task. */
    #[Test]
    public function aRoutineResultTaskIsFoundOnceAnAbnormalValueArrives(): void
    {
        $report = $this->newResult('');
        $uuid = $this->taskFor("result:$report", ['priority' => 'routine']);
        $found = fn(): bool => in_array($uuid, $this->sources->abnormalRoutineResultTasks(500), true);

        self::assertFalse($found());
        QueryUtils::sqlStatementThrowException("INSERT INTO procedure_result (procedure_report_id, abnormal) VALUES (?, 'high')", [$report]);
        self::assertTrue($found());
    }
}
