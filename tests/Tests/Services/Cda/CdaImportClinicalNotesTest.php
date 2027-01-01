<?php

/**
 * A C-CDA import gives the notes of one document a single form id and registers it in each
 * encounter they belong to. Each of those encounters finds its own registration, and the id is
 * one no other Clinical Notes form has.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Cda;

use Carecoordination\Model\CarecoordinationTable;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Services\Cda\CdaTemplateImportDispose;
use OpenEMR\Services\ClinicalNotesFormIds;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CdaImportClinicalNotesTest extends TestCase
{
    // A synthetic patient; no patient_data row is needed, and every row made here is removed.
    private const PID = 990671;
    private const ENCOUNTERS = ['2026-02-01' => 99067101, '2026-03-01' => 99067102];

    protected function setUp(): void
    {
        $this->removeRows();
        foreach (self::ENCOUNTERS as $date => $encounter) {
            QueryUtils::sqlInsert('INSERT INTO form_encounter (date, pid, encounter) VALUES (?, ?, ?)', [$date, self::PID, $encounter]);
        }
    }

    protected function tearDown(): void
    {
        $this->removeRows();
    }

    #[Test]
    public function eachEncounterFindsItsOwnRegistrationOfTheImportedForm(): void
    {
        $formId = $this->importNotes();

        foreach (self::ENCOUNTERS as $encounter) {
            $this->assertSame(
                ['pid' => self::PID, 'encounter' => $encounter],
                EncounterFormAccess::fetchFormOwner($formId, 'clinical_notes', self::PID, $encounter),
            );
        }
    }

    #[Test]
    public function anImportedFormTakesAnIdThatAFormWithoutNotesDoesNotHave(): void
    {
        // A form saved without notes is registered but has no row in form_clinical_notes, so the
        // largest id there doesn't count it.
        $largest = QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(form_id), 0) AS largest FROM form_clinical_notes', 'largest');
        $empty = (EncounterFormAccess::canonicalId($largest) ?? 0) + 1;
        $this->register($empty);

        $this->assertNotSame($empty, $this->importNotes());
    }

    #[Test]
    public function theNextIdSkipsOnesInUse(): void
    {
        $ids = new ClinicalNotesFormIds();
        $last = $ids->next();
        $this->register($last + 1);
        QueryUtils::sqlInsert(
            'INSERT INTO form_clinical_notes (form_id, pid, encounter) VALUES (?, ?, ?)',
            [$last + 2, self::PID, self::ENCOUNTERS['2026-02-01']],
        );

        $this->assertGreaterThan($last + 2, $ids->next());
    }

    /**
     * Import one note for each encounter, and return the form id the notes share.
     */
    private function importNotes(): int
    {
        $notes = [];
        foreach (array_keys(self::ENCOUNTERS) as $date) {
            $notes[] = [
                'encounter_extension' => '',
                'date' => $date,
                'code' => 'LOINC:11506-3',
                'text' => 'Progress note',
                'description' => 'Fixture note of ' . $date,
                'plan_type' => 'progress_note',
            ];
        }
        (new CdaTemplateImportDispose())->InsertClinicalNote($notes, self::PID, $this->createStub(CarecoordinationTable::class), 0);

        $rows = QueryUtils::fetchRecords(
            'SELECT form_id, encounter FROM form_clinical_notes WHERE pid = ? AND description IS NOT NULL ORDER BY encounter',
            [self::PID],
        );
        $this->assertSame(
            array_values(self::ENCOUNTERS),
            array_map(EncounterFormAccess::canonicalId(...), array_column($rows, 'encounter')),
            'each note is stored in its own encounter',
        );
        $formIds = array_unique(array_map(EncounterFormAccess::canonicalId(...), array_column($rows, 'form_id')));
        $this->assertCount(1, $formIds, 'the notes share one form id');
        $this->assertNotNull($formIds[0]);
        return $formIds[0];
    }

    private function register(int $formId): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO forms (date, encounter, form_name, form_id, pid, formdir) VALUES (NOW(), ?, ?, ?, ?, ?)',
            [self::ENCOUNTERS['2026-02-01'], 'Clinical Notes Form', $formId, self::PID, 'clinical_notes'],
        );
    }

    private function removeRows(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM forms WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_clinical_notes WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ?', [self::PID]);
    }
}
