<?php

/**
 * Which medications the active and inactive lists keep.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\ActiveMedicationListService;
use PHPUnit\Framework\TestCase;

class ActiveMedicationListEligibilityTest extends TestCase
{
    private int $pid = 0;

    /** @var list<array{string, string}> */
    private array $insertedOptions = [];

    protected function setUp(): void
    {
        $this->pid = random_int(800_000_000, 899_999_999);
        $this->insertList('Current aspirin', 1, 'none');
        $this->insertList('Ends today', 1, 'today');
        $this->insertList('Ended yesterday', 1, 'yesterday');
        $this->insertList('Stopped lisinopril', 0, 'none');
    }

    protected function tearDown(): void
    {
        if ($this->pid < 1) {
            return;
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM lists WHERE pid = ?', [$this->pid]);
        QueryUtils::sqlStatementThrowException('DELETE FROM prescriptions WHERE patient_id = ?', [$this->pid]);
        foreach ($this->insertedOptions as [$listId, $optionId]) {
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM list_options WHERE list_id = ? AND option_id = ?',
                [$listId, $optionId],
            );
        }
    }

    /**
     * The active list keeps current medications and drops stopped or expired ones.
     */
    public function testActiveListOmitsStoppedAndExpiredMedications(): void
    {
        $titles = $this->titles((new ActiveMedicationListService())->getActiveList($this->pid));

        $this->assertSame(['Current aspirin'], $titles);
    }

    /**
     * A resolved medication stays off the active list even when its end date is today.
     */
    public function testResolvedMedicationIsInactive(): void
    {
        $this->insertList('Resolved warfarin', 1, 'today', 1);
        $service = new ActiveMedicationListService();
        $active = $this->titles($service->getActiveList($this->pid));
        $inactive = $this->titles($service->getInactiveList($this->pid, $service->getActiveList($this->pid)));

        $this->assertNotContains('Resolved warfarin', $active);
        $this->assertContains('Resolved warfarin', $inactive);
    }

    /**
     * The inactive list keeps stopped and expired medications and drops current ones.
     */
    public function testInactiveListKeepsHistoryAndOmitsCurrentMedications(): void
    {
        $service = new ActiveMedicationListService();
        $titles = $this->titles($service->getInactiveList($this->pid, $service->getActiveList($this->pid)));

        $this->assertSame(['Ends today', 'Ended yesterday', 'Stopped lisinopril'], $titles);
    }

    /**
     * Prescription rows follow active and end date, and a positive form id joins its title.
     */
    public function testPrescriptionRowsFollowActiveEndDateAndForm(): void
    {
        $formId = $this->insertOption('drug_form', 'Tablet');
        $intervalId = $this->insertOption('drug_interval', 'Daily');
        $unitId = $this->insertOption('drug_units', 'mg');
        $this->insertPrescription('Current lisinopril', 1, 'none', $formId, $intervalId, $unitId, 0);
        $this->insertPrescription('Ended atorvastatin', 1, 'yesterday', 0, 0, 0, 0);
        $this->insertPrescription('Inactive metformin', 0, 'none', 0, 0, 0, 0);
        $this->insertPrescription('Uploaded rosuvastatin', 1, 'none', 0, 0, 0, 1);

        $globals = OEGlobalsBag::getInstance();
        $previousEnable = $globals->getBoolean('erx_enable');
        $previousDisplay = $globals->getBoolean('erx_medication_display');
        $globals->set('erx_enable', '0');
        $globals->set('erx_medication_display', '0');
        $service = new ActiveMedicationListService();
        $hidden = [];
        try {
            $active = $service->getActiveList($this->pid);
            $inactive = $service->getInactiveList($this->pid, $active);
            $activeTitles = $this->titles($active);
            $inactiveTitles = $this->titles($inactive);

            $this->assertContains('Current lisinopril', $activeTitles);
            $this->assertContains('Uploaded rosuvastatin', $activeTitles);
            $this->assertNotContains('Ended atorvastatin', $activeTitles);
            $this->assertNotContains('Inactive metformin', $activeTitles);
            $this->assertContains('Ended atorvastatin', $inactiveTitles);
            $this->assertContains('Inactive metformin', $inactiveTitles);

            $current = null;
            $ended = null;
            foreach ($active as $row) {
                if ($row['title'] === 'Current lisinopril') {
                    $current = $row;
                }
            }
            foreach ($inactive as $row) {
                if ($row['title'] === 'Ended atorvastatin') {
                    $ended = $row;
                }
            }
            $this->assertIsArray($current);
            $this->assertStringContainsString('Tablet', $current['dose']);
            $this->assertStringContainsString('Daily', $current['dose']);
            $this->assertStringContainsString('mg', $current['dose']);
            $this->assertIsArray($ended);
            $this->assertStringNotContainsString('Tablet', $ended['dose']);
            $this->assertStringContainsString('10', $ended['dose']);

            $globals->set('erx_enable', '1');
            $globals->set('erx_medication_display', '1');
            $hidden = $this->titles($service->getActiveList($this->pid));
        } finally {
            $globals->set('erx_enable', $previousEnable);
            $globals->set('erx_medication_display', $previousDisplay);
        }
        $this->assertNotContains('Uploaded rosuvastatin', $hidden);
        $this->assertContains('Current lisinopril', $hidden);
    }

    /**
     * @param list<array{title: string}> $rows
     * @return list<string>
     */
    private function titles(array $rows): array
    {
        $titles = [];
        foreach ($rows as $row) {
            $titles[] = $row['title'];
        }
        sort($titles);

        return $titles;
    }

    /**
     * Store one medication issue dated from the database clock.
     */
    private function insertList(string $title, int $activity, string $endKind, int $outcome = 0): void
    {
        $sql = match ($endKind) {
            'none' => 'INSERT INTO lists (pid, type, title, activity, outcome, begdate, enddate) VALUES (?, ?, ?, ?, ?, CURDATE(), NULL)',
            'today' => 'INSERT INTO lists (pid, type, title, activity, outcome, begdate, enddate) VALUES (?, ?, ?, ?, ?, CURDATE(), CURDATE())',
            'yesterday' => 'INSERT INTO lists (pid, type, title, activity, outcome, begdate, enddate) VALUES (?, ?, ?, ?, ?, CURDATE(), DATE_SUB(CURDATE(), INTERVAL 1 DAY))',
            default => throw new \LogicException('Unknown medication end kind'),
        };
        QueryUtils::sqlInsert($sql, [$this->pid, 'medication', $title, $activity, $outcome]);
    }

    /**
     * Store one prescription. A zero form, interval, or unit must not join a list title.
     */
    private function insertPrescription(
        string $drug,
        int $active,
        string $endKind,
        int $form,
        int $interval,
        int $unit,
        int $uploaded
    ): void {
        $sql = match ($endKind) {
            'none' => <<<'SQL'
                INSERT INTO prescriptions (
                    patient_id, drug, dosage, size, active, start_date, end_date,
                    form, `interval`, unit, erx_uploaded, txDate, usage_category_title
                ) VALUES (
                    ?, ?, '10', '20', ?, CURDATE(), NULL,
                    ?, ?, ?, ?, CURDATE(), ''
                )
                SQL,
            'yesterday' => <<<'SQL'
                INSERT INTO prescriptions (
                    patient_id, drug, dosage, size, active, start_date, end_date,
                    form, `interval`, unit, erx_uploaded, txDate, usage_category_title
                ) VALUES (
                    ?, ?, '10', '20', ?, CURDATE(), DATE_SUB(CURDATE(), INTERVAL 1 DAY),
                    ?, ?, ?, ?, CURDATE(), ''
                )
                SQL,
            default => throw new \LogicException('Unknown prescription end kind'),
        };
        QueryUtils::sqlInsert($sql, [$this->pid, $drug, $active, $form, $interval, $unit, $uploaded]);
    }

    /**
     * Store one list title under an unused option id and record it only after insert.
     */
    private function insertOption(string $listId, string $title): int
    {
        $optionId = null;
        for ($attempt = 0; $attempt < 20; ++$attempt) {
            $candidate = random_int(900_000, 999_999);
            $exists = QueryUtils::fetchSingleValue(
                'SELECT 1 AS found FROM list_options WHERE list_id = ? AND option_id = ?',
                'found',
                [$listId, (string) $candidate]
            );
            if ($exists === null) {
                $optionId = $candidate;
                break;
            }
        }
        if ($optionId === null) {
            throw new \RuntimeException('Could not allocate an unused list option id');
        }
        QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO list_options (list_id, option_id, title, seq, activity)
            VALUES (?, ?, ?, 1, 1)
            SQL,
            [$listId, (string) $optionId, $title]
        );
        $this->insertedOptions[] = [$listId, (string) $optionId];

        return $optionId;
    }
}
