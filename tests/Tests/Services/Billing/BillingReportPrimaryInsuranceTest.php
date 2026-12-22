<?php

/**
 * Database-backed coverage for the Billing Manager's "Primary Insurance"
 * search criteria.
 *
 * The criteria is a correlated subquery on insurance_data, so what matters is
 * which encounters the report query returns for a company: charges that were
 * never billed (no claims row), a policy that changed between visits, and a
 * company that is only the secondary.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (C) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\BillingReport;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BillingReportPrimaryInsuranceTest extends TestCase
{
    // Named so the second company sorts before the first, and with an
    // ampersand, which the drop-down must not hand over already escaped.
    private const FIRST_NAME = 'Fixture Payer Two & Sons';

    private const SECOND_NAME = 'Fixture Payer One';

    private int $pid;

    private int $firstCompany;

    private int $secondCompany;

    private int $nextEncounter;

    /** @var list<int> Encounter numbers created by a test, torn down afterwards. */
    private array $encounters = [];

    private mixed $originalCriteria;

    protected function setUp(): void
    {
        $this->originalCriteria = $_REQUEST['final_this_page_criteria'] ?? null;

        // patient_data.pid and insurance_companies.id are not auto-increment,
        // so pick values above the current max and insert them explicitly.
        $this->pid = $this->nextValue("SELECT COALESCE(MAX(pid), 0) + 1 AS next FROM patient_data");
        QueryUtils::sqlInsert(
            "INSERT INTO patient_data (pid, lname, fname, mname) VALUES (?, ?, ?, ?)",
            [$this->pid, 'Primary', 'Fixture', '']
        );

        $this->firstCompany = $this->nextValue("SELECT COALESCE(MAX(id), 0) + 1 AS next FROM insurance_companies");
        $this->secondCompany = $this->firstCompany + 1;
        foreach ([$this->firstCompany => self::FIRST_NAME, $this->secondCompany => self::SECOND_NAME] as $id => $name) {
            QueryUtils::sqlInsert("INSERT INTO insurance_companies (id, name) VALUES (?, ?)", [$id, $name]);
        }

        $this->nextEncounter = $this->nextValue("SELECT COALESCE(MAX(encounter), 0) + 1 AS next FROM form_encounter");
    }

    protected function tearDown(): void
    {
        foreach ($this->encounters as $encounter) {
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM billing WHERE pid = ? AND encounter = ?",
                [$this->pid, $encounter]
            );
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM claims WHERE patient_id = ? AND encounter_id = ?",
                [$this->pid, $encounter]
            );
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM form_encounter WHERE pid = ? AND encounter = ?",
                [$this->pid, $encounter]
            );
        }
        $this->encounters = [];

        QueryUtils::sqlStatementThrowException("DELETE FROM insurance_data WHERE pid = ?", [$this->pid]);
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM insurance_companies WHERE id IN (?, ?)",
            [$this->firstCompany, $this->secondCompany]
        );
        QueryUtils::sqlStatementThrowException("DELETE FROM patient_data WHERE pid = ?", [$this->pid]);

        if ($this->originalCriteria === null) {
            unset($_REQUEST['final_this_page_criteria']);
        } else {
            $_REQUEST['final_this_page_criteria'] = $this->originalCriteria;
        }
    }

    #[Test]
    public function chargesThatWereNeverBilledAreFoundByTheirPrimaryInsurance(): void
    {
        $this->addPolicy('primary', $this->firstCompany, '2026-01-01', null);
        $encounter = $this->addEncounterWithCharge('2026-03-15 09:00:00');

        $this->assertSame([$encounter], $this->search($this->primaryInsurance($this->firstCompany)));
        $this->assertSame([], $this->search($this->primaryInsurance($this->secondCompany)));
        $this->assertSame(
            [$encounter],
            $this->search($this->primaryInsurance($this->firstCompany), 'billing.billed|=|0'),
            'The criteria combines with Billing Status = Unbilled'
        );
        $this->assertSame(
            [],
            $this->search('claims.payer_id|=|' . $this->firstCompany),
            'Insurance Company goes by the claims table, which has no row before a claim is generated'
        );
    }

    #[Test]
    public function aBilledEncounterIsFoundToo(): void
    {
        $this->addPolicy('primary', $this->firstCompany, '2026-01-01', null);
        $encounter = $this->addEncounterWithCharge('2026-03-15 09:00:00');
        QueryUtils::sqlStatementThrowException(
            "UPDATE billing SET billed = 1 WHERE pid = ? AND encounter = ?",
            [$this->pid, $encounter]
        );
        QueryUtils::sqlInsert(
            "INSERT INTO claims (patient_id, encounter_id, version, payer_id, status, payer_type, bill_process) " .
            "VALUES (?, ?, 1, ?, 2, 1, 0)",
            [$this->pid, $encounter, $this->firstCompany]
        );

        $this->assertSame([$encounter], $this->search($this->primaryInsurance($this->firstCompany)));
        $this->assertSame([], $this->search($this->primaryInsurance($this->firstCompany), 'billing.billed|=|0'));
    }

    #[Test]
    public function thePolicyInEffectOnTheDateOfServiceDecides(): void
    {
        $this->addPolicy('primary', $this->firstCompany, '2026-01-01', '2026-06-30');
        $this->addPolicy('primary', $this->secondCompany, '2026-07-01', null);
        $underFirst = $this->addEncounterWithCharge('2026-03-15 09:00:00');
        // The afternoon of the first policy's last day is still that policy.
        $lastDayOfFirst = $this->addEncounterWithCharge('2026-06-30 14:30:00');
        $underSecond = $this->addEncounterWithCharge('2026-07-10 09:00:00');
        $beforeAnyPolicy = $this->addEncounterWithCharge('2025-12-31 09:00:00');

        $this->assertSame([$underFirst, $lastDayOfFirst], $this->search($this->primaryInsurance($this->firstCompany)));
        $this->assertSame([$underSecond], $this->search($this->primaryInsurance($this->secondCompany)));
        $this->assertNotContains($beforeAnyPolicy, $this->search($this->primaryInsurance($this->firstCompany)));
    }

    #[Test]
    public function aZeroEndDateIsAnOpenEnd(): void
    {
        $this->addPolicy('primary', $this->firstCompany, '2026-01-01', '0000-00-00');
        $encounter = $this->addEncounterWithCharge('2026-03-15 09:00:00');

        $this->assertSame([$encounter], $this->search($this->primaryInsurance($this->firstCompany)));
    }

    #[Test]
    public function anUndatedPolicyLosesToADatedOneAndTheLaterOfTwoUndatedWins(): void
    {
        $this->addPolicy('primary', $this->firstCompany, null, null);
        $this->addPolicy('primary', $this->secondCompany, null, null);
        $undatedOnly = $this->addEncounterWithCharge('2026-03-15 09:00:00');

        $this->assertSame([], $this->search($this->primaryInsurance($this->firstCompany)));
        $this->assertSame([$undatedOnly], $this->search($this->primaryInsurance($this->secondCompany)));

        $this->addPolicy('primary', $this->firstCompany, '2026-06-01', null);
        $afterDatedStart = $this->addEncounterWithCharge('2026-06-15 09:00:00');

        $this->assertSame([$afterDatedStart], $this->search($this->primaryInsurance($this->firstCompany)));
        $this->assertSame([$undatedOnly], $this->search($this->primaryInsurance($this->secondCompany)));
    }

    #[Test]
    public function aCompanyStoredWithWhitespaceOrLeadingZerosIsStillThatCompany(): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO insurance_data (pid, type, provider, date, date_end) " .
            "VALUES (?, 'primary', ?, '2026-01-01', '2026-05-31')",
            [$this->pid, ' 0' . $this->firstCompany . ' ']
        );
        QueryUtils::sqlInsert(
            "INSERT INTO insurance_data (pid, type, provider, date) VALUES (?, 'primary', ?, '2026-06-01')",
            [$this->pid, "\t00" . $this->firstCompany . "\r\n"]
        );
        $withSpaces = $this->addEncounterWithCharge('2026-03-15 09:00:00');
        $withTabs = $this->addEncounterWithCharge('2026-06-15 09:00:00');

        $this->assertSame([$withSpaces, $withTabs], $this->search($this->primaryInsurance($this->firstCompany)));
        $this->assertSame(
            [$withSpaces, $withTabs],
            $this->search(BillingReport::PRIMARY_INSURANCE_KEY . '|=|00' . $this->firstCompany)
        );
        $this->assertSame([], $this->search($this->primaryInsurance($this->secondCompany)));
    }

    #[Test]
    public function aSecondaryInsuranceDoesNotCount(): void
    {
        $this->addPolicy('primary', $this->firstCompany, '2026-01-01', null);
        $this->addPolicy('secondary', $this->secondCompany, '2026-01-01', null);
        $encounter = $this->addEncounterWithCharge('2026-03-15 09:00:00');

        $this->assertSame([$encounter], $this->search($this->primaryInsurance($this->firstCompany)));
        $this->assertSame([], $this->search($this->primaryInsurance($this->secondCompany)));
    }

    #[Test]
    public function aValueThatIsNotACompanyIdMatchesNothing(): void
    {
        $this->addPolicy('primary', $this->firstCompany, '2026-01-01', null);
        $this->addEncounterWithCharge('2026-03-15 09:00:00');

        $this->assertSame([], $this->search(BillingReport::PRIMARY_INSURANCE_KEY . "|=|' OR '1' = '1"));
        $this->assertSame([], $this->search(BillingReport::PRIMARY_INSURANCE_KEY . '|=|'));
        $this->assertSame([], $this->search(BillingReport::PRIMARY_INSURANCE_KEY . '|=|0'));
        // The value holds another criterion's key: it is still read as a company id, and rejected.
        $this->assertSame([], $this->search(BillingReport::PRIMARY_INSURANCE_KEY . '|=|billing.billed|=|0'));
    }

    #[Test]
    public function theDropDownListsCompaniesByNameWithoutEscapingThem(): void
    {
        $options = BillingReport::buildArrayForReport(BillingReport::PRIMARY_INSURANCE_OPTIONS_QUERY);

        $this->assertSame(self::FIRST_NAME, $options[$this->firstCompany] ?? null);
        $this->assertSame(self::SECOND_NAME, $options[$this->secondCompany] ?? null);
        $ids = array_keys($options);
        $this->assertLessThan(
            array_search($this->firstCompany, $ids, true),
            array_search($this->secondCompany, $ids, true),
            'Companies come in name order, not id order'
        );
    }

    private function primaryInsurance(int $companyId): string
    {
        return BillingReport::PRIMARY_INSURANCE_KEY . '|=|' . $companyId;
    }

    /**
     * Runs the Billing Manager query for the fixture patient with the given
     * criteria, as the search form submits them.
     *
     * @return list<int> Encounter numbers found, in ascending order
     */
    private function search(string ...$criteria): array
    {
        $_REQUEST['final_this_page_criteria'] = ['form_encounter.pid|=|' . $this->pid, ...$criteria];

        $found = [];
        foreach (BillingReport::getBillsBetween('%') as $row) {
            $encounter = is_array($row) ? ($row['enc_encounter'] ?? null) : null;
            if (is_numeric($encounter)) {
                $found[] = (int) $encounter;
            }
        }
        sort($found);

        return $found;
    }

    private function addPolicy(string $type, int $companyId, ?string $from, ?string $to): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO insurance_data (pid, type, provider, date, date_end) VALUES (?, ?, ?, ?, ?)",
            [$this->pid, $type, (string) $companyId, $from, $to]
        );
    }

    private function addEncounterWithCharge(string $dateOfService): int
    {
        $encounter = $this->nextEncounter++;
        $this->encounters[] = $encounter;
        QueryUtils::sqlInsert(
            "INSERT INTO form_encounter (pid, encounter, date) VALUES (?, ?, ?)",
            [$this->pid, $encounter, $dateOfService]
        );
        QueryUtils::sqlInsert(
            "INSERT INTO billing (pid, encounter, date, code_type, code, fee, units, billed, activity, authorized) " .
            "VALUES (?, ?, ?, 'CPT4', '99213', 100.00, 1, 0, 1, 1)",
            [$this->pid, $encounter, $dateOfService]
        );

        return $encounter;
    }

    private function nextValue(string $sql): int
    {
        $value = QueryUtils::fetchSingleValue($sql, 'next', []);

        return is_numeric($value) ? (int) $value : 1;
    }
}
