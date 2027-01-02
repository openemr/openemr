<?php

/**
 * The patient dashboard shows the last care plan form added in the patient's latest encounter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Forms;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\Forms\CarePlanFormService;
use OpenEMR\Services\FormService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CarePlanFormServiceTest extends TestCase
{
    // A synthetic patient; no patient_data row is needed, and every row made here is removed.
    private const PID = 990673;
    private const EARLIER = 99067301;
    private const LATEST = 99067302;

    protected function setUp(): void
    {
        $this->removeRows();
    }

    protected function tearDown(): void
    {
        $this->removeRows();
    }

    #[Test]
    public function theMostRecentCarePlanIsTheLastOneOfTheLatestEncounter(): void
    {
        foreach ([self::LATEST => '2026-03-01', self::EARLIER => '2026-02-01'] as $encounter => $date) {
            QueryUtils::sqlInsert(
                'INSERT INTO form_encounter (date, pid, encounter) VALUES (?, ?, ?)',
                [$date, self::PID, $encounter],
            );
        }
        $this->addPlan(self::LATEST, 'Fixture first plan');
        $this->addPlan(self::LATEST, 'Fixture second plan');
        $this->addPlan(self::EARLIER, 'Fixture earlier plan');

        $plan = (new CarePlanFormService(new FormService()))->getMostRecentCarePlanForPid(self::PID);

        $this->assertNotNull($plan);
        $this->assertSame(self::LATEST, $plan['encounter']);
        $this->assertSame(['Fixture second plan'], array_column($plan['rows'], 'description'));
    }

    private function addPlan(int $encounter, string $text): void
    {
        $formId = (new CarePlanFormService(new FormService()))->getNextFormId();
        QueryUtils::sqlInsert(
            'INSERT INTO forms (date, encounter, form_name, form_id, pid, formdir) VALUES (NOW(), ?, ?, ?, ?, ?)',
            [$encounter, CarePlanFormService::FORM_NAME, $formId, self::PID, CarePlanFormService::FORM_DIR],
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO form_care_plan (id, pid, encounter, description) VALUES (?, ?, ?, ?)',
            [$formId, self::PID, $encounter, $text],
        );
    }

    private function removeRows(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM forms WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_care_plan WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ?', [self::PID]);
    }
}
