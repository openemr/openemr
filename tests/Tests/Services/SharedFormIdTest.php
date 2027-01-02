<?php

/**
 * Two patients' forms can have the same form id. Each patient's record shows only their own rows.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use Carecoordination\Model\EncounterccdadispatchTable;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\CarePlanService;
use OpenEMR\Services\EncounterFormIds;
use OpenEMR\Services\ObservationService;
use OpenEMR\Tests\Fixtures\FunctionalStatusFixtureManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SharedFormIdTest extends TestCase
{
    private FunctionalStatusFixtureManager $fixtures;

    /** @var list<array{pid: int, uuid: string, encounter: int, text: string}> */
    private array $patients = [];

    protected function setUp(): void
    {
        $this->fixtures = new FunctionalStatusFixtureManager();
        foreach (['Fixture first patient', 'Fixture second patient'] as $text) {
            $patient = $this->fixtures->createTestPatient();
            $encounter = $this->fixtures->createTestEncounter($patient['pid']);
            $this->patients[] = [
                'pid' => $patient['pid'],
                'uuid' => $patient['uuid'],
                'encounter' => $encounter['encounter'],
                'text' => $text,
            ];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->patients as ['pid' => $pid]) {
            QueryUtils::sqlStatementThrowException('DELETE FROM forms WHERE pid = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM form_care_plan WHERE pid = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM form_functional_cognitive_status WHERE pid = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM form_observation WHERE pid = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM questionnaire_response WHERE patient_id = ?', [$pid]);
        }
        $this->fixtures->removeFixtures();
    }

    #[Test]
    public function eachPatientsCarePlanHoldsOnlyTheirRows(): void
    {
        $formId = EncounterFormIds::CarePlan->next();
        foreach ($this->patients as ['pid' => $pid, 'encounter' => $encounter, 'text' => $text]) {
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                INSERT INTO form_care_plan (
                    id,
                    date,
                    pid,
                    encounter,
                    activity,
                    code,
                    codetext,
                    description,
                    care_plan_type
                )
                VALUES (?, '2026-12-01', ?, ?, 1, '', '', ?, 'plan_of_care')
                SQL,
                [$formId, $pid, $encounter, $text],
            );
            $this->register($formId, 'care_plan', $pid, $encounter);
        }

        [$first, $second] = $this->patients;
        $exported = (new EncounterccdadispatchTable())->getPlanOfCare($first['pid'], $first['encounter']);
        $this->assertStringContainsString($first['text'], $exported);
        $this->assertStringNotContainsString($second['text'], $exported);

        $plans = (new CarePlanService())->getAll([], true, $first['uuid'])->getData();
        $this->assertIsArray($plans);
        $this->assertCount(1, $plans);
        $this->assertIsArray($plans[0]);
        $this->assertIsArray($plans[0]['details']);
        $this->assertSame([$first['text']], array_column($plans[0]['details'], 'description'));
    }

    #[Test]
    public function eachPatientsFunctionalStatusHoldsOnlyTheirRows(): void
    {
        $formId = EncounterFormIds::FunctionalCognitiveStatus->next();
        foreach ($this->patients as ['pid' => $pid, 'encounter' => $encounter, 'text' => $text]) {
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                INSERT INTO form_functional_cognitive_status (
                    id, date, pid, encounter, activity, code, codetext, description
                )
                VALUES (?, '2026-12-01', ?, ?, 0, 'SNOMED-CT:105504002', ?, ?)
                SQL,
                [$formId, $pid, $encounter, $text, $text],
            );
            $this->register($formId, 'functional_cognitive_status', $pid, $encounter);
        }

        [$first, $second] = $this->patients;
        $exported = (new EncounterccdadispatchTable())->getFunctionalCognitiveStatus($first['pid']);
        $this->assertStringContainsString($first['text'], $exported);
        $this->assertStringNotContainsString($second['text'], $exported);
    }

    #[Test]
    public function anObservationFormInSeveralEncountersPrefersTheOpenOne(): void
    {
        [$first, $second] = $this->patients;
        $later = $this->fixtures->createTestEncounter($first['pid'])['encounter'];
        $observations = new ObservationService();
        $formId = $observations->getNextFormId();
        $this->register($formId, ObservationService::FORM_DIR, $first['pid'], $first['encounter']);
        $this->register($formId, ObservationService::FORM_DIR, $first['pid'], $later);

        $this->assertSame($later, $observations->observationFormEncounter($formId, $first['pid'], $later));
        $this->assertSame($first['encounter'], $observations->observationFormEncounter($formId, $first['pid'], $second['encounter']));
        $this->assertSame($first['encounter'], $observations->observationFormEncounter($formId, $first['pid']));
        $this->assertNull($observations->observationFormEncounter($formId, $second['pid'], $second['encounter']));
    }

    #[Test]
    public function anObservationShowsOnlyAResponseOfItsOwnPatient(): void
    {
        [$first, $second] = $this->patients;
        $observations = new ObservationService();
        $shown = [];
        foreach ([$first, $second] as ['pid' => $responsePid, 'text' => $text]) {
            $response = QueryUtils::sqlInsert(
                'INSERT INTO questionnaire_response (response_id, questionnaire_name, patient_id, status) VALUES (?, ?, ?, ?)',
                ['fixture-' . $responsePid, $text, $responsePid, 'completed'],
            );
            $observation = QueryUtils::sqlInsert(
                <<<'SQL'
                INSERT INTO form_observation (
                    form_id,
                    date,
                    pid,
                    encounter,
                    activity,
                    code,
                    description,
                    questionnaire_response_id
                )
                VALUES (?, '2026-12-01', ?, ?, 1, 'OETest:1', 'Fixture observation', ?)
                SQL,
                [$observations->getNextFormId(), $first['pid'], $first['encounter'], $response],
            );
            $found = $observations->getObservationById($observation, $first['pid']);
            $this->assertNotNull($found);
            $linked = $found['questionnaire_response'];
            $shown[] = [$found['questionnaire_name'], is_array($linked) ? $linked['questionnaire_name'] : null];
        }

        $this->assertSame([[$first['text'], $first['text']], [null, null]], $shown);
    }

    private function register(int $formId, string $formDir, int $pid, int $encounter): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO forms (date, encounter, form_name, form_id, pid, formdir) VALUES (NOW(), ?, ?, ?, ?, ?)',
            [$encounter, 'Fixture form', $formId, $pid, $formDir],
        );
    }
}
