<?php

/**
 * FeeSheetPayer::forVisit() against insurance_data rows: the payer written to a
 * visit's billing rows is the primary policy in force on the visit date, by the
 * effective-insurance rule, and null when none is.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    doctorman <72957035+doctorman@users.noreply.github.com>
 * @copyright Copyright (c) 2026 doctorman <72957035+doctorman@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Billing\FeeSheetPayer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../library/patient.inc.php';

final class FeeSheetPayerTest extends TestCase
{
    private FixtureManager $fixtureManager;
    private int $pid;

    /**
     * One fixture patient with no policies.
     */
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
        $this->removePolicies();
    }

    protected function tearDown(): void
    {
        $this->removePolicies();
        $this->fixtureManager->removePatientFixtures();
    }

    private function removePolicies(): void
    {
        $uuids = QueryUtils::fetchTableColumn(
            "SELECT `uuid` FROM `insurance_data` WHERE `pid` = ? AND `plan_name` = 'test-fixture' AND `uuid` IS NOT NULL",
            'uuid',
            [$this->pid]
        );
        foreach ($uuids as $uuid) {
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM `uuid_registry` WHERE `table_name` = 'insurance_data' AND `uuid` = ?",
                [$uuid]
            );
        }
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM `insurance_data` WHERE `pid` = ? AND `plan_name` = 'test-fixture'",
            [$this->pid]
        );
    }

    /**
     * Company ids needn't exist: which policy is in force is read from insurance_data alone.
     */
    private function addPolicy(string $type, ?string $provider, ?string $start, ?string $end): void
    {
        $uuid = (new UuidRegistry(['table_name' => 'insurance_data']))->createUuid();
        QueryUtils::sqlInsert(
            "INSERT INTO `insurance_data` (`uuid`, `pid`, `type`, `provider`, `date`, `date_end`, `plan_name`)"
            . " VALUES (?, ?, ?, ?, ?, ?, 'test-fixture')",
            [$uuid, $this->pid, $type, $provider, $start, $end]
        );
    }

    /**
     * @param list<array{string, ?string, ?string, ?string}> $policies type, company, start, end
     */
    #[Test]
    #[DataProvider('cases')]
    public function choosesThePayerInForceOnTheVisitDate(array $policies, string $visitDate, ?string $expected): void
    {
        foreach ($policies as [$type, $provider, $start, $end]) {
            $this->addPolicy($type, $provider, $start, $end);
        }
        self::assertSame($expected, FeeSheetPayer::forVisit($this->pid, $visitDate));
    }

    /**
     * @return array<string, array{list<array{string, ?string, ?string, ?string}>, string, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function cases(): array
    {
        $two = [
            ['primary', '101', '2026-01-01', '2026-06-30'],
            ['primary', '202', '2026-07-01', null],
        ];
        return [
            'visit in the older of two primaries' => [$two, '2026-05-15', '101'],
            'visit in the newer of two primaries' => [$two, '2026-12-18', '202'],
            'visit before every policy' => [$two, '2025-01-01', null],
            'visit time of day is ignored' => [$two, '2026-05-15 13:45:00', '101'],
            'a 0000-00-00 end is open' => [[['primary', '101', '2026-01-01', '0000-00-00']], '2026-05-15', '101'],
            'a newer primary with a 0000-00-00 end wins over an older open one' => [
                [['primary', '101', '2024-01-01', null], ['primary', '202', '2025-01-01', '0000-00-00']],
                '2025-06-01',
                '202',
            ],
            'a dated row with no company is no insurance that day' => [
                [['primary', '101', '2026-01-01', null], ['primary', '', '2026-03-01', null]],
                '2026-05-15',
                null,
            ],
            'an undated blank row is no payer' => [[['primary', '', null, null]], '2026-05-15', null],
            'no policies' => [[], '2026-05-15', null],
            'only a secondary' => [[['secondary', '303', '2026-01-01', null]], '2026-05-15', null],
            'zero visit date' => [[['primary', '101', '2026-01-01', null]], '0000-00-00', null],
            'blank visit date' => [[['primary', '101', '2026-01-01', null]], '', null],
        ];
    }
}
