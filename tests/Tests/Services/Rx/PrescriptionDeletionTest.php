<?php

/**
 * Deleting a prescription removes it and its medication list entry together, or removes neither.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Rx;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Logging\Audit\Event;
use OpenEMR\Common\Logging\Audit\SinkInterface;
use OpenEMR\Common\Logging\AuditConfig;
use OpenEMR\Common\Logging\BreakglassCheckerInterface;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Rx\PrescriptionDeletion;
use OpenEMR\Tests\Isolated\Services\Background\RecordingLogger;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class PrescriptionDeletionTest extends TestCase
{
    /** No patient has this pid, so the rows below belong only to this test. */
    private const PID = 987654321;
    private const DRUG = 'Fixture drug for deletion';

    private int $prescriptionId;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
        $this->prescriptionId = QueryUtils::sqlInsert(
            'INSERT INTO prescriptions (patient_id, drug) VALUES (?, ?)',
            [self::PID, self::DRUG]
        );
        foreach ([['medication', self::DRUG], ['medication', 'Another drug'], ['allergy', self::DRUG]] as [$type, $title]) {
            QueryUtils::sqlInsert(
                'INSERT INTO lists (pid, type, title) VALUES (?, ?, ?)',
                [self::PID, $type, $title]
            );
        }
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DROP TABLE IF EXISTS prescription_deletion_fixture');
        QueryUtils::sqlStatementThrowException('DELETE FROM prescriptions WHERE patient_id = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException(
            'DELETE lm FROM lists_medication lm INNER JOIN lists l ON l.id = lm.list_id WHERE l.pid = ?',
            [self::PID]
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM lists WHERE pid = ?', [self::PID]);
    }

    #[Test]
    public function thePrescriptionAndItsMedicationAreDeletedAndAudited(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->once())->method('record')->with(self::callback(
            static fn (Event $event): bool => $event->event === 'delete'
                && $event->user === 'some-user'
                && $event->group === 'Default'
                && $event->patientId === self::PID
                && $event->success === 1
                && $event->comments === base64_encode(self::DRUG . ' prescription/medication removed')
        ));

        $this->deletion($sink)->delete($this->prescriptionId);

        self::assertSame(0, $this->prescriptionCount());
        self::assertSame(['allergy: ' . self::DRUG, 'medication: Another drug'], $this->listEntries());
    }

    #[Test]
    public function aFailedDeletionKeepsTheMedicationAndIsNotAudited(): void
    {
        $this->makePrescriptionUndeletable();
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');

        $failure = null;
        try {
            $this->deletion($sink)->delete($this->prescriptionId);
        } catch (SqlQueryException $e) {
            $failure = $e;
        }

        self::assertInstanceOf(SqlQueryException::class, $failure);
        self::assertSame(1, $this->prescriptionCount());
        self::assertContains('medication: ' . self::DRUG, $this->listEntries());
    }

    #[Test]
    public function aFailedAuditIsLoggedWithoutFailingTheDeletion(): void
    {
        $sink = self::createStub(SinkInterface::class);
        $sink->method('record')->willThrowException(new \RuntimeException('audit log unavailable'));

        $this->deletion($sink)->delete($this->prescriptionId);

        self::assertSame(0, $this->prescriptionCount());
        self::assertCount(1, $this->logger->records);
    }

    #[Test]
    public function linkedMedicationIsDeletedEvenWhenTitleDiffersAndUnlinkedDuplicatesRemain(): void
    {
        $linkedListId = QueryUtils::sqlInsert(
            'INSERT INTO lists (pid, type, title) VALUES (?, ?, ?)',
            [self::PID, 'medication', ' ' . self::DRUG . ' ']
        );
        QueryUtils::sqlInsert(
            'INSERT INTO lists_medication (list_id, prescription_id, usage_category_title, request_intent_title) VALUES (?, ?, ?, ?)',
            [$linkedListId, $this->prescriptionId, '', '']
        );

        $sink = self::createStub(SinkInterface::class);
        $this->deletion($sink)->delete($this->prescriptionId);

        self::assertSame(0, $this->prescriptionCount());
        self::assertSame(
            ['allergy: ' . self::DRUG, 'medication: Another drug', 'medication: ' . self::DRUG],
            $this->listEntries()
        );
        $remainingLinks = QueryUtils::fetchRecords(
            'SELECT id FROM lists_medication WHERE list_id = ?',
            [$linkedListId]
        );
        self::assertSame([], $remainingLinks);
    }

    #[Test]
    public function sharedLinkedMedicationIsRelinkedWhenAnotherPrescriptionUsesTheSameDrug(): void
    {
        $secondPrescriptionId = QueryUtils::sqlInsert(
            'INSERT INTO prescriptions (patient_id, drug) VALUES (?, ?)',
            [self::PID, self::DRUG]
        );
        $linkedListId = QueryUtils::sqlInsert(
            'INSERT INTO lists (pid, type, title) VALUES (?, ?, ?)',
            [self::PID, 'medication', ' ' . self::DRUG]
        );
        QueryUtils::sqlInsert(
            'INSERT INTO lists_medication (list_id, prescription_id, usage_category_title, request_intent_title) VALUES (?, ?, ?, ?)',
            [$linkedListId, $this->prescriptionId, '', '']
        );

        $sink = self::createStub(SinkInterface::class);
        $this->deletion($sink)->delete($this->prescriptionId);

        self::assertSame(0, $this->prescriptionCount());
        self::assertContains('medication:  ' . self::DRUG, $this->listEntries());
        $link = QueryUtils::querySingleRow(
            'SELECT prescription_id FROM lists_medication WHERE list_id = ?',
            [$linkedListId]
        );
        self::assertIsArray($link);
        self::assertIsNumeric($link['prescription_id']);
        self::assertSame($secondPrescriptionId, (int) $link['prescription_id']);
    }

    #[Test]
    public function unlinkedLegacyFallbackDeletesOnlyOneMatchingMedicationEntry(): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO lists (pid, type, title) VALUES (?, ?, ?)',
            [self::PID, 'medication', self::DRUG]
        );

        $sink = self::createStub(SinkInterface::class);
        $this->deletion($sink)->delete($this->prescriptionId);

        self::assertSame(0, $this->prescriptionCount());
        self::assertSame(
            ['allergy: ' . self::DRUG, 'medication: Another drug', 'medication: ' . self::DRUG],
            $this->listEntries()
        );
    }

    #[Test]
    public function aMissingPrescriptionChangesNothing(): void
    {
        $sink = $this->createMock(SinkInterface::class);
        $sink->expects($this->never())->method('record');
        QueryUtils::sqlStatementThrowException('DELETE FROM prescriptions WHERE id = ?', [$this->prescriptionId]);

        $this->deletion($sink)->delete($this->prescriptionId);

        self::assertCount(3, $this->listEntries());
    }

    /**
     * Points a foreign key at the prescription, so the database refuses to delete it.
     */
    private function makePrescriptionUndeletable(): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL_UPGRADE'
            CREATE TABLE prescription_deletion_fixture (
                prescription_id int(11) NOT NULL,
                FOREIGN KEY (prescription_id) REFERENCES prescriptions (id)
            ) ENGINE=InnoDB
            SQL_UPGRADE
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO prescription_deletion_fixture (prescription_id) VALUES (?)',
            [$this->prescriptionId]
        );
    }

    private function deletion(SinkInterface $sink): PrescriptionDeletion
    {
        $auditLogger = new EventAuditLogger(
            sink: $sink,
            session: new Session(new MockArraySessionStorage()),
            config: new AuditConfig(
                enabled: true,
                forceBreakglass: false,
                queryEvents: false,
                httpRequestEvents: false,
                enabledEventTypes: [],
            ),
            breakglassChecker: self::createStub(BreakglassCheckerInterface::class),
            clock: ServiceContainer::getClock(),
        );
        return new PrescriptionDeletion($auditLogger, $this->logger, 'some-user', 'Default');
    }

    private function prescriptionCount(): int
    {
        return count(QueryUtils::fetchRecords('SELECT id FROM prescriptions WHERE id = ?', [$this->prescriptionId]));
    }

    /**
     * @return array<mixed>
     */
    private function listEntries(): array
    {
        return QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT CONCAT(type, ': ', title) AS entry
            FROM lists
            WHERE pid = ?
            ORDER BY entry
            SQL,
            'entry',
            [self::PID]
        );
    }
}
