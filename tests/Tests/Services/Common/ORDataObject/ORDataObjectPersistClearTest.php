<?php

/**
 * DB-backed tests that ORDataObject::persist() can clear a field on edit
 * without blanking columns the object never loaded.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\ORDataObject;

use OpenEMR\Billing\X12Partner;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\FormVitals;
use OpenEMR\Common\ORDataObject\Address;
use OpenEMR\Common\ORDataObject\ORDataObject;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Note;
use OpenEMR\Forms\Soap\FormSOAP;
use OpenEMR\Rx\Prescription;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ORDataObjectPersistClearTest extends TestCase
{
    /** Marks rows this test writes, so tearDown can find them. */
    private const FOREIGN_ID = 987654321;

    /** @var list<array{string, int}> table and id of each row to delete */
    private array $rows = [];

    public static function setUpBeforeClass(): void
    {
        require_once OEGlobalsBag::getInstance()->getProjectDir() . '/interface/forms/soap/FormSOAP.class.php';
    }

    protected function tearDown(): void
    {
        foreach ($this->rows as [$table, $id]) {
            QueryUtils::sqlStatementThrowException('DELETE FROM ' . QueryUtils::escapeTableName($table) . ' WHERE id = ?', [$id]);
        }
        $this->rows = [];
    }

    #[Test]
    public function clearsAStringFieldThatWasLoadedWithAValue(): void
    {
        $id = $this->insertNote('old note', 5);

        $note = $this->loadNote($id);
        $note->set_note('');
        $note->persist();

        $row = $this->fetchNoteRow($id);
        $this->assertSame('', $row['note']);
        $this->assertSame(5, $row['owner']);
    }

    #[Test]
    public function writesNullToANullableColumnThatWasLoadedWithAValue(): void
    {
        $id = $this->insertNote('kept', 5);

        $note = $this->loadNote($id);
        $note->set_owner(null);
        $note->persist();

        $row = $this->fetchNoteRow($id);
        $this->assertNull($row['owner']);
        $this->assertSame('kept', $row['note']);
    }

    #[Test]
    public function keepsANotNullColumnWhenItsValueBecomesNull(): void
    {
        $id = $this->insertNote('kept', 5);

        $note = $this->loadNote($id);
        $note->set_foreign_id(null);
        $note->persist();

        $this->assertSame(self::FOREIGN_ID, $this->fetchNoteRow($id)['foreign_id']);
    }

    #[Test]
    public function aPartialSaveKeepsColumnsTheObjectNeverLoaded(): void
    {
        $id = $this->insertNote('kept', 5);

        $note = $this->newNote();
        $note->set_id($id);
        $note->set_owner(9);
        $note->persist();

        $row = $this->fetchNoteRow($id);
        $this->assertSame('kept', $row['note']);
        $this->assertSame(9, $row['owner']);
    }

    #[Test]
    public function aFieldLoadedEmptyIsNotWritten(): void
    {
        $id = $this->insertNote(null, 5);

        $note = $this->loadNote($id);
        $note->set_note('');
        $note->persist();

        $this->assertNull($this->fetchNoteRow($id)['note']);
    }

    #[Test]
    public function anInsertLeavesEmptyFieldsToTheColumnDefault(): void
    {
        $note = $this->newNote();
        $note->set_foreign_id(self::FOREIGN_ID);
        $note->set_note('');
        $note->persist();
        $id = $this->track('notes', $note->get_id());

        $row = $this->fetchNoteRow($id);
        $this->assertNull($row['note']);
        $this->assertNull($row['owner']);
    }

    #[Test]
    public function clearsAFieldSavedEarlierOnTheSameObject(): void
    {
        $note = $this->newNote();
        $note->set_foreign_id(self::FOREIGN_ID);
        $note->set_note('first');
        $note->persist();
        $id = $this->track('notes', $note->get_id());

        $note->set_note('');
        $note->persist();

        $this->assertSame('', $this->fetchNoteRow($id)['note']);
    }

    #[Test]
    public function bindsBooleansAndDatesAsTheirColumnValues(): void
    {
        $id = $this->insertNote('kept', 5);

        $note = $this->loadNote($id);
        $note->set_owner(false);
        $note->set_date(new \DateTime('2026-01-02 03:04:05'));
        $note->persist();

        $row = $this->fetchNoteRow($id);
        $this->assertSame(0, $row['owner']);
        $this->assertSame('2026-01-02 03:04:05', $row['date']);
    }

    #[Test]
    public function refusesAValueWithNoStringForm(): void
    {
        $id = $this->insertNote('kept', 5);

        $note = $this->loadNote($id);
        $note->set_note([]);

        $this->expectException(\UnexpectedValueException::class);
        $note->persist();
    }

    #[Test]
    public function refusesToSaveWithoutATable(): void
    {
        $object = new class extends ORDataObject {
        };

        $this->expectException(\LogicException::class);
        $object->persist();
    }

    #[Test]
    public function aNotNullColumnKeptOnNullCanStillBeClearedLater(): void
    {
        $id = $this->insertNote('kept', 5);

        $note = $this->loadNote($id);
        $note->set_foreign_id(null);
        $note->persist();
        $note->set_foreign_id('');
        $note->persist();

        // OpenEMR's empty sql_mode stores '' in an int column as 0.
        $this->assertSame(0, $this->fetchNoteRow($id)['foreign_id']);
    }

    #[Test]
    public function aStoredZeroLoadsAndCanBeCleared(): void
    {
        $id = $this->insertNote('0', 5);

        $note = $this->loadNote($id);
        $this->assertSame('0', $note->get_note());
        $note->set_note('');
        $note->persist();

        $this->assertSame('', $this->fetchNoteRow($id)['note']);
    }

    #[Test]
    public function anInactivePrescriptionStaysInactiveWhenEdited(): void
    {
        $rx = new Prescription();
        $rx->set_patient_id(1);
        $rx->set_drug('Amoxicillin');
        $rx->set_active(0);
        $rx->persist();
        $id = $this->track('prescriptions', $rx->get_id());

        $edit = new Prescription($id);
        $this->assertSame(0, $edit->get_active());
        $edit->set_note('Discontinued');
        $edit->persist();

        $this->assertEquals(['active' => 0], $this->fetchRow('prescriptions', $id, ['active']));
    }

    #[Test]
    public function loadingAPrescriptionDoesNotTouchTheMedicationList(): void
    {
        $rx = new Prescription();
        $rx->set_patient_id(1);
        $rx->set_drug('Ordataobject Testdrug');
        $rx->persist();
        $rxId = $this->track('prescriptions', $rx->get_id());
        $listId = $this->track('lists', QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO lists (date, begdate, type, activity, pid, title)
            VALUES (NOW(), CURDATE(), 'medication', 1, 1, ?)
            SQL,
            ['Ordataobject Testdrug'],
        ));

        $edit = new Prescription($rxId);
        $edit->set_note('Note-only edit');
        $edit->persist();

        $this->assertEquals(['activity' => 1], $this->fetchRow('lists', $listId, ['activity']));
    }

    #[Test]
    public function aDosageEditOnAMedicationListPrescriptionUpdatesItsListEntry(): void
    {
        $rx = new Prescription();
        $rx->set_patient_id(1);
        $rx->set_drug('Ordataobject Listdrug');
        $rx->set_dosage('1 tab');
        $rx->set_medication(1);
        $rx->persist();
        $rxId = $this->track('prescriptions', $rx->get_id());
        $link = QueryUtils::querySingleRow('SELECT id, list_id FROM lists_medication WHERE prescription_id = ?', [$rxId]);
        $this->assertIsArray($link);
        $this->track('lists_medication', $link['id']);
        $this->track('lists', $link['list_id']);

        // Edit the dosage as FeeSheet does, without calling set_medication().
        $edit = new Prescription($rxId);
        $edit->set_dosage('2 tabs');
        $edit->persist();

        $instructions = QueryUtils::fetchSingleValue('SELECT drug_dosage_instructions FROM lists_medication WHERE prescription_id = ?', 'drug_dosage_instructions', [$rxId]);
        $this->assertIsString($instructions);
        $this->assertStringContainsString('2 tabs', $instructions);
    }

    #[Test]
    public function prescriptionNoteCanBeCleared(): void
    {
        $rx = new Prescription();
        $rx->set_patient_id(1);
        $rx->set_drug('Amoxicillin');
        $rx->set_note('Take with food');
        $rx->persist();
        $id = $this->track('prescriptions', $rx->get_id());

        $edit = new Prescription($id);
        $this->assertSame('Take with food', $edit->get_note());
        $edit->set_note('');
        $edit->persist();

        $this->assertSame(['drug' => 'Amoxicillin', 'note' => ''], $this->fetchRow('prescriptions', $id, ['drug', 'note']));
    }

    #[Test]
    public function vitalsNoteCanBeCleared(): void
    {
        $vitals = new FormVitals();
        $vitals->set_pid(1);
        $vitals->set_note('Patient anxious');
        $vitals->set_bps('120');
        $vitals->persist();
        $id = $this->track('form_vitals', $vitals->get_id());

        $edit = new FormVitals($id);
        $this->assertSame('Patient anxious', $edit->get_note());
        $edit->set_note('');
        $edit->persist();

        $this->assertSame(['note' => '', 'bps' => '120'], $this->fetchRow('form_vitals', $id, ['note', 'bps']));
    }

    #[Test]
    public function soapAssessmentCanBeCleared(): void
    {
        $soap = new FormSOAP();
        $soap->set_pid(1);
        $soap->set_assessment('Viral URI');
        $soap->set_plan('Fluids');
        $soap->persist();
        $id = $this->track('form_soap', $soap->get_id());

        $edit = new FormSOAP($id);
        $this->assertSame('Viral URI', $edit->get_assessment());
        $edit->set_assessment('');
        $edit->persist();

        $this->assertSame(['assessment' => '', 'plan' => 'Fluids'], $this->fetchRow('form_soap', $id, ['assessment', 'plan']));
    }

    #[Test]
    public function addressLine2CanBeCleared(): void
    {
        $address = new Address();
        $address->set_line1('1 Main St');
        $address->set_line2('Suite 4');
        $address->persist(self::FOREIGN_ID);
        $id = $this->track('addresses', $address->get_id());

        $edit = new Address($id);
        $edit->set_line2('');
        $edit->persist();

        $this->assertSame(['line1' => '1 Main St', 'line2' => ''], $this->fetchRow('addresses', $id, ['line1', 'line2']));
    }

    #[Test]
    public function noteTextCanBeCleared(): void
    {
        $note = new Note();
        $note->set_note('Call back Tuesday');
        $note->persist(self::FOREIGN_ID);
        $id = $this->track('notes', $note->get_id());

        $edit = new Note($id);
        $edit->set_note('');
        $edit->persist();

        $this->assertSame(['note' => ''], $this->fetchRow('notes', $id, ['note']));
    }

    #[Test]
    public function x12PartnerIdNumberCanBeCleared(): void
    {
        $partner = new X12Partner();
        $partner->set_name('Clearinghouse');
        $partner->set_id_number('ETIN-1');
        $partner->persist();
        $id = $this->track('x12_partners', $partner->get_id());

        $edit = new X12Partner($id);
        $edit->set_id_number('');
        $edit->persist();

        $this->assertSame(['name' => 'Clearinghouse', 'id_number' => ''], $this->fetchRow('x12_partners', $id, ['name', 'id_number']));
    }

    private function track(string $table, mixed $id): int
    {
        $this->assertIsNumeric($id);
        $id = (int) $id;
        $this->rows[] = [$table, $id];
        return $id;
    }

    /**
     * @param non-empty-list<string> $columns
     * @return array<mixed>
     */
    private function fetchRow(string $table, int $id, array $columns): array
    {
        $select = implode(', ', array_map(fn(string $column): string => QueryUtils::escapeColumnName($column, [$table]), $columns));
        $row = QueryUtils::querySingleRow('SELECT ' . $select . ' FROM ' . QueryUtils::escapeTableName($table) . ' WHERE id = ?', [$id]);
        $this->assertIsArray($row);
        return $row;
    }

    private function insertNote(?string $note, ?int $owner): int
    {
        $id = QueryUtils::generateId();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO notes (id, foreign_id, note, owner) VALUES (?, ?, ?, ?)',
            [$id, self::FOREIGN_ID, $note, $owner],
        );
        return $this->track('notes', $id);
    }

    /**
     * @return array{note: ?string, owner: ?int, foreign_id: int, date: ?string}
     */
    private function fetchNoteRow(int $id): array
    {
        $row = QueryUtils::querySingleRow('SELECT note, owner, foreign_id, date FROM notes WHERE id = ?', [$id]);
        $this->assertIsArray($row);
        $note = $row['note'];
        $owner = $row['owner'];
        $foreignId = $row['foreign_id'];
        $date = $row['date'];
        $this->assertTrue($note === null || is_string($note));
        $this->assertTrue($owner === null || is_numeric($owner));
        $this->assertIsNumeric($foreignId);
        $this->assertTrue($date === null || is_string($date));
        return [
            'note' => $note,
            'owner' => $owner === null ? null : (int) $owner,
            'foreign_id' => (int) $foreignId,
            'date' => $date,
        ];
    }

    private function loadNote(int $id): NotesRow
    {
        $note = $this->newNote();
        $note->set_id($id);
        $note->populate();
        return $note;
    }

    private function newNote(): NotesRow
    {
        return new NotesRow();
    }
}
