<?php

/**
 * InsuranceService::getNewestPolicy(): the policy on file at a level with the latest effective date.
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
use OpenEMR\Services\InsuranceService;
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InsuranceServiceNewestPolicyTest extends TestCase
{
    /** Company ids no real data uses; setUp() and tearDown() remove them. */
    private const OLD = 990016801;
    private const CURRENT = 990016802;
    private const FUTURE = 990016803;
    private const SECOND = 990016804;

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

    #[Test]
    public function itReturnsTheLatestEffectiveDateInForceOrNot(): void
    {
        $this->addPolicy('primary', self::OLD, '2024-01-01', '2024-12-31', 'OLD-1');
        $this->addPolicy('primary', self::FUTURE, '2099-01-01', null, 'FUTURE-1');
        $this->addPolicy('primary', self::CURRENT, '2025-01-01', null, 'CURRENT-1');

        $policy = (new InsuranceService())->getNewestPolicy($this->pid, InsuranceLevel::Primary);

        self::assertSame('FUTURE-1', $policy['policy_number'] ?? null);
        self::assertSame('Future Payer', $policy['provider_name'] ?? null);
    }

    #[Test]
    public function itMatchesTheRowGetInsuranceDataReturns(): void
    {
        $this->addPolicy('primary', self::OLD, '2024-01-01', '2024-12-31', 'OLD-1');
        $this->addPolicy('primary', self::CURRENT, '2025-01-01', null, 'CURRENT-1');

        $legacy = getInsuranceData($this->pid, 'primary');
        $policy = (new InsuranceService())->getNewestPolicy($this->pid, InsuranceLevel::Primary);

        self::assertIsArray($legacy);
        self::assertSame($legacy['id'], $policy['id'] ?? null);
        self::assertSame($legacy['uuid'], $policy['uuid'] ?? null);
        self::assertSame($legacy['provider_name'], $policy['provider_name'] ?? null);
    }

    #[Test]
    public function itKeepsEachLevelToItself(): void
    {
        $this->addPolicy('primary', self::CURRENT, '2025-01-01', null, 'CURRENT-1');
        $this->addPolicy('secondary', self::SECOND, '2023-01-01', null, 'SECOND-1');

        $service = new InsuranceService();

        self::assertSame('SECOND-1', $service->getNewestPolicy($this->pid, InsuranceLevel::Secondary)['policy_number'] ?? null);
        self::assertSame([], $service->getNewestPolicy($this->pid, InsuranceLevel::Tertiary));
    }

    #[Test]
    public function itReturnsNothingForAPatientWithNoPolicies(): void
    {
        self::assertSame([], (new InsuranceService())->getNewestPolicy($this->pid, InsuranceLevel::Primary));
    }
}
