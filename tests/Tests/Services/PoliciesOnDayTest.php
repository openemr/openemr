<?php

/**
 * PoliciesOnDay::read() against stored policies: each level on its own, by the service's rule.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\Insurance\InsuranceLevel;
use OpenEMR\Services\Insurance\PoliciesOnDay;
use OpenEMR\Services\InsuranceService;
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PoliciesOnDayTest extends TestCase
{
    /** Company ids no real data uses; setUp() and tearDown() remove them. */
    private const OLD = 990016572;
    private const CURRENT = 990016573;
    private const FUTURE = 990016574;
    private const SECOND = 990016575;

    private FixtureManager $fixtureManager;
    private int $pid;

    protected function setUp(): void
    {
        $this->fixtureManager = new FixtureManager();
        $this->fixtureManager->installPatientFixtures();
        $pid = QueryUtils::fetchSingleValue(
            "SELECT `pid` FROM `patient_data` WHERE `pubpid` LIKE ? ORDER BY `pid` LIMIT 1",
            'pid',
            [FixtureManager::PATIENT_FIXTURE_PUBPID_PREFIX . '%']
        );
        if (!is_numeric($pid)) {
            self::fail('patient fixture not found');
        }
        $this->pid = (int) $pid;
        $this->cleanUp();
        foreach ([self::OLD => 'Old Payer', self::CURRENT => 'Current Payer', self::FUTURE => 'Future Payer', self::SECOND => 'Second Payer'] as $id => $name) {
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO `insurance_companies` (`id`, `uuid`, `name`) VALUES (?, ?, ?)",
                [$id, (new UuidRegistry(['table_name' => 'insurance_companies']))->createUuid(), $name]
            );
        }
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->fixtureManager->removePatientFixtures();
    }

    private function cleanUp(): void
    {
        $companies = [self::OLD, self::CURRENT, self::FUTURE, self::SECOND];
        $marks = implode(',', array_fill(0, count($companies), '?'));
        QueryUtils::sqlStatementThrowException(
            "DELETE `r` FROM `uuid_registry` AS `r` JOIN `insurance_data` AS `d` ON `d`.`uuid` = `r`.`uuid` WHERE `d`.`pid` = ?",
            [$this->pid]
        );
        QueryUtils::sqlStatementThrowException("DELETE FROM `insurance_data` WHERE `pid` = ?", [$this->pid]);
        QueryUtils::sqlStatementThrowException(
            "DELETE `r` FROM `uuid_registry` AS `r` JOIN `insurance_companies` AS `c` ON `c`.`uuid` = `r`.`uuid` WHERE `c`.`id` IN ($marks)",
            $companies
        );
        QueryUtils::sqlStatementThrowException("DELETE FROM `insurance_companies` WHERE `id` IN ($marks)", $companies);
    }

    private function addPolicy(string $type, int $company, ?string $start, ?string $end, string $policyNumber): void
    {
        QueryUtils::sqlInsert(
            "INSERT INTO `insurance_data` (`uuid`, `pid`, `type`, `provider`, `date`, `date_end`, `policy_number`)"
            . " VALUES (?, ?, ?, ?, ?, ?, ?)",
            [(new UuidRegistry(['table_name' => 'insurance_data']))->createUuid(), $this->pid, $type, (string) $company, $start, $end, $policyNumber]
        );
    }

    private function read(mixed $date): PoliciesOnDay
    {
        return PoliciesOnDay::read(new InsuranceService(), $this->pid, $date);
    }

    /**
     * A 2026 visit: the old plan has ended, the current one's end was stored as 0000-00-00
     * (open), and the newest starts in 2027. The secondary shows on its own.
     */
    #[Test]
    public function aVisitShowsThePoliciesInForceOnItsDay(): void
    {
        $this->addPolicy('primary', self::OLD, '2025-01-01', '2025-12-31', 'P-OLD');
        $this->addPolicy('primary', self::CURRENT, '2026-01-01', '0000-00-00', 'P-CUR');
        $this->addPolicy('primary', self::FUTURE, '2027-01-01', null, 'P-FUT');
        $this->addPolicy('secondary', self::SECOND, '2025-01-01', null, 'S-1');

        $policies = $this->read('2026-06-01 09:00:00');

        self::assertSame('Current Payer', $policies->companyName(InsuranceLevel::Primary));
        self::assertSame(self::CURRENT, $policies->companyId(InsuranceLevel::Primary));
        self::assertSame('P-CUR', $policies->column(InsuranceLevel::Primary, 'policy_number'));
        self::assertSame('Current Payer', $policies->row(InsuranceLevel::Primary)['provider_name'] ?? null);
        self::assertSame('Second Payer', $policies->companyName(InsuranceLevel::Secondary));
        self::assertSame('Old Payer', $this->read('2025-06-01')->companyName(InsuranceLevel::Primary));
    }

    /**
     * getEffectiveInsurances() gives nothing here, because its list stops at the empty primary.
     */
    #[Test]
    public function aCurrentSecondaryShowsAfterThePrimaryHasEnded(): void
    {
        $this->addPolicy('primary', self::OLD, '2025-01-01', '2025-12-31', 'P-OLD');
        $this->addPolicy('secondary', self::SECOND, '2025-01-01', null, 'S-1');

        $policies = $this->read('2026-06-01');

        self::assertFalse($policies->has(InsuranceLevel::Primary));
        self::assertSame('Second Payer', $policies->companyName(InsuranceLevel::Secondary));
        self::assertSame('S-1', $policies->column(InsuranceLevel::Secondary, 'policy_number'));
    }

    /**
     * Each case pairs a visit date with how the patient id is given: as stored, or a form
     * storedId() rejects but a cast to int would read as the same patient.
     *
     * @return array<string, array{?string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unreadable(): array
    {
        return [
            'no date' => ['', 'as stored'],
            'a zero date' => ['0000-00-00 00:00:00', 'as stored'],
            'a null date' => [null, 'as stored'],
            'a patient id with trailing text' => ['2026-06-01', 'trailing text'],
            'a patient id with a decimal' => ['2026-06-01', 'decimal'],
        ];
    }

    /**
     * The policy has no dates, so it is in force on any day the guards let through: only
     * they keep it out.
     */
    #[Test]
    #[DataProvider('unreadable')]
    public function aDateOrPatientItCantReadGivesNoPolicies(?string $date, string $pidForm): void
    {
        $this->addPolicy('primary', self::CURRENT, null, null, 'P-CUR');
        $pid = match ($pidForm) {
            'trailing text' => $this->pid . 'x',
            'decimal' => $this->pid . '.0',
            default => $this->pid,
        };

        self::assertTrue($this->read('2026-06-01')->has(InsuranceLevel::Primary), 'the undated policy is in force');
        self::assertFalse(PoliciesOnDay::read(new InsuranceService(), $pid, $date)->has(InsuranceLevel::Primary));
    }
}
