<?php

/**
 * The quality reports find patients by the billing facility of their primary or referring provider.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../library/clinical_rules.php';

final class PrimaryProviderBillingFacilityTest extends TestCase
{
    /** Ids no fixture uses. */
    private const FACILITY = 9916998;
    private const OTHER_FACILITY = 9916999;
    private const ASSIGNED = 9916981;
    private const REFERRED = 9916982;
    private const ELSEWHERE = 9916983;

    private int $assignedProvider;
    private int $referringProvider;

    protected function setUp(): void
    {
        $this->removeFixtures();
        $this->assignedProvider = $this->addProvider(self::FACILITY);
        $this->referringProvider = $this->addProvider(self::FACILITY);
        $otherProvider = $this->addProvider(self::OTHER_FACILITY);

        $this->addPatient(self::ASSIGNED, $this->assignedProvider);
        $this->addPatient(self::REFERRED, $otherProvider);
        $this->addPatient(self::ELSEWHERE, $otherProvider);
        $this->addReferral(self::REFERRED, $this->referringProvider);
        $this->addReferral(self::ELSEWHERE, $otherProvider);
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
    }

    #[Test]
    public function findsPatientsOfEveryProviderInTheFacility(): void
    {
        $this->assertFinds([self::ASSIGNED, self::REFERRED]);
        self::assertSame(2, buildPatientArrayPrimaryProviderBillingFacility(0, 0, true, self::FACILITY));
    }

    #[Test]
    public function findsPatientsOfOneProviderInTheFacility(): void
    {
        $this->assertFinds([self::ASSIGNED], $this->assignedProvider);
        $this->assertFinds([self::REFERRED], $this->referringProvider);
    }

    #[Test]
    public function readsPatientsInBatches(): void
    {
        $this->assertFinds([self::ASSIGNED], null, 1, 1);
        $this->assertFinds([self::REFERRED], null, 2, 1);
        $this->assertFinds([self::REFERRED], $this->referringProvider, 1, 1);
    }

    /**
     * @param list<int> $pids
     */
    private function assertFinds(array $pids, ?int $provider = null, int $start = 0, int $batchSize = 0): void
    {
        self::assertEquals(
            array_map(static fn(int $pid): array => ['pid' => $pid], $pids),
            buildPatientArrayPrimaryProviderBillingFacility($start, $batchSize, false, self::FACILITY, $provider)
        );
    }

    private function addProvider(int $facility): int
    {
        return QueryUtils::sqlInsert('INSERT INTO `users` (`billing_facility_id`) VALUES (?)', [$facility]);
    }

    private function addPatient(int $pid, int $provider): void
    {
        QueryUtils::sqlInsert('INSERT INTO `patient_data` (`pid`, `providerID`) VALUES (?, ?)', [$pid, $provider]);
    }

    private function addReferral(int $pid, int $provider): void
    {
        $id = QueryUtils::sqlInsert("INSERT INTO `transactions` (`pid`, `title`) VALUES (?, 'LBTref')", [$pid]);
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `lbt_data` (`form_id`, `field_id`, `field_value`) VALUES (?, 'refer_from', ?)",
            [$id, $provider]
        );
    }

    private function removeFixtures(): void
    {
        $pids = [self::ASSIGNED, self::REFERRED, self::ELSEWHERE];
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM `lbt_data` WHERE `form_id` IN (SELECT `id` FROM `transactions` WHERE `pid` IN (?, ?, ?))',
            $pids
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM `transactions` WHERE `pid` IN (?, ?, ?)', $pids);
        QueryUtils::sqlStatementThrowException('DELETE FROM `patient_data` WHERE `pid` IN (?, ?, ?)', $pids);
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM `users` WHERE `billing_facility_id` IN (?, ?)',
            [self::FACILITY, self::OTHER_FACILITY]
        );
    }
}
