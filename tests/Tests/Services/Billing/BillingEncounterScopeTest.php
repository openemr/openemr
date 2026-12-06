<?php

/**
 * The fee sheet's diagnosis page deletes and clears billing rows by an id from
 * the request. These tests pin that a write reaches only rows in the given
 * patient's encounter, and that the encounter's creator is read correctly for
 * the encounters/coding ownership rule.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\BillingUtilities;
use OpenEMR\Billing\EncounterBillingScope;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class BillingEncounterScopeTest extends TestCase
{
    private const PATIENT = 991771001;
    private const OTHER_PATIENT = 991771002;
    private const ENCOUNTER = 991771101;
    private const OTHER_ENCOUNTER = 991771102;

    private int $ownRow;
    private int $otherEncounterRow;
    private int $otherPatientRow;

    protected function setUp(): void
    {
        $this->cleanTestRecords();
        $this->ownRow = $this->insertBilling(self::PATIENT, self::ENCOUNTER);
        $this->otherEncounterRow = $this->insertBilling(self::PATIENT, self::OTHER_ENCOUNTER);
        $this->otherPatientRow = $this->insertBilling(self::OTHER_PATIENT, self::ENCOUNTER);
    }

    protected function tearDown(): void
    {
        $this->cleanTestRecords();
    }

    public function testDeleteReachesTheRowInTheActiveEncounter(): void
    {
        BillingUtilities::deleteBillingInEncounter($this->ownRow, self::PATIENT, self::ENCOUNTER);

        self::assertSame(0, $this->activity($this->ownRow));
    }

    public function testDeleteLeavesRowsOutsideTheActiveEncounterAlone(): void
    {
        BillingUtilities::deleteBillingInEncounter($this->otherEncounterRow, self::PATIENT, self::ENCOUNTER);
        BillingUtilities::deleteBillingInEncounter($this->otherPatientRow, self::PATIENT, self::ENCOUNTER);

        self::assertSame(1, $this->activity($this->otherEncounterRow));
        self::assertSame(1, $this->activity($this->otherPatientRow));
    }

    public function testClearReachesTheRowInTheActiveEncounter(): void
    {
        BillingUtilities::clearBillingInEncounter($this->ownRow, self::PATIENT, self::ENCOUNTER);

        self::assertSame('', $this->justify($this->ownRow));
    }

    public function testClearLeavesRowsOutsideTheActiveEncounterAlone(): void
    {
        BillingUtilities::clearBillingInEncounter($this->otherEncounterRow, self::PATIENT, self::ENCOUNTER);
        BillingUtilities::clearBillingInEncounter($this->otherPatientRow, self::PATIENT, self::ENCOUNTER);

        self::assertSame('ICD10:J06.9', $this->justify($this->otherEncounterRow));
        self::assertSame('ICD10:J06.9', $this->justify($this->otherPatientRow));
    }

    public function testEncounterCreatorIsTheNewpatientFormUser(): void
    {
        $this->insertForm(self::PATIENT, self::ENCOUNTER, 'vitals', 'someone-else');
        $this->insertForm(self::PATIENT, self::ENCOUNTER, 'newpatient', 'creator');
        $this->insertForm(self::OTHER_PATIENT, self::ENCOUNTER, 'newpatient', 'other-patient-creator');

        self::assertSame('creator', BillingUtilities::getEncounterCreator(self::PATIENT, self::ENCOUNTER));
    }

    public function testEncounterCreatorIgnoresDeletedForms(): void
    {
        $this->insertForm(self::PATIENT, self::ENCOUNTER, 'newpatient', 'creator', deleted: true);

        self::assertNull(BillingUtilities::getEncounterCreator(self::PATIENT, self::ENCOUNTER));
    }

    public function testWithoutCodingAnyEncounterOnlyTheCreatorMayEdit(): void
    {
        $this->insertForm(self::PATIENT, self::ENCOUNTER, 'newpatient', 'creator');

        self::assertTrue($this->scopeFor('creator')->mayEdit(false));
        self::assertFalse($this->scopeFor('someone-else')->mayEdit(false));
    }

    public function testScopedDeleteAndClearReachOnlyTheScopedEncounter(): void
    {
        $scope = $this->scopeFor('creator');

        $scope->deleteBilling($this->ownRow);
        $scope->deleteBilling($this->otherPatientRow);
        $scope->clearJustification($this->otherEncounterRow);

        self::assertSame(0, $this->activity($this->ownRow));
        self::assertSame(1, $this->activity($this->otherPatientRow));
        self::assertSame('ICD10:J06.9', $this->justify($this->otherEncounterRow));
    }

    private function scopeFor(string $user): EncounterBillingScope
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('pid', self::PATIENT);
        $session->set('encounter', self::ENCOUNTER);
        $session->set('authUser', $user);
        $scope = EncounterBillingScope::fromSession($session);
        self::assertInstanceOf(EncounterBillingScope::class, $scope);
        return $scope;
    }

    private function insertBilling(int $pid, int $encounter): int
    {
        return QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO `billing` (
                `date`, `code_type`, `code`, `pid`, `encounter`, `activity`, `justify`
            )
            VALUES (NOW(), 'CPT4', '99213', ?, ?, 1, 'ICD10:J06.9')
            SQL,
            [$pid, $encounter],
        );
    }

    private function insertForm(int $pid, int $encounter, string $formdir, string $user, bool $deleted = false): void
    {
        QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO `forms` (
                `date`,
                `encounter`,
                `form_name`,
                `form_id`,
                `pid`,
                `user`,
                `deleted`,
                `formdir`
            )
            VALUES (NOW(), ?, ?, 1, ?, ?, ?, ?)
            SQL,
            [$encounter, $formdir, $pid, $user, $deleted ? 1 : 0, $formdir],
        );
    }

    private function activity(int $id): int
    {
        $activity = QueryUtils::fetchSingleValue('SELECT `activity` FROM `billing` WHERE `id` = ?', 'activity', [$id]);
        if (is_string($activity) && ctype_digit($activity)) {
            $activity = (int) $activity;
        }
        if (!is_int($activity)) {
            // @codeCoverageIgnoreStart
            // Defensive — setUp() inserts every row the tests read, so CI never reaches this.
            self::fail('billing row is missing');
            // @codeCoverageIgnoreEnd
        }
        return $activity;
    }

    private function justify(int $id): string
    {
        $justify = QueryUtils::fetchSingleValue('SELECT `justify` FROM `billing` WHERE `id` = ?', 'justify', [$id]);
        self::assertIsString($justify);
        return $justify;
    }

    private function cleanTestRecords(): void
    {
        foreach ([self::PATIENT, self::OTHER_PATIENT] as $pid) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `billing` WHERE `pid` = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `forms` WHERE `pid` = ?', [$pid]);
        }
    }
}
