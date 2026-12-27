<?php

/**
 * Tests that the C-CDA vitals query honors the encounter filter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Cda;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\Cda\CdaVitalsExportQuery;
use OpenEMR\Tests\Fixtures\FunctionalStatusFixtureManager;
use PHPUnit\Framework\TestCase;

final class CdaVitalsExportQueryTest extends TestCase
{
    private FunctionalStatusFixtureManager $fixtures;

    /** @var list<int> */
    private array $vitalsIds = [];

    /** @var list<int> */
    private array $formIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new FunctionalStatusFixtureManager();
    }

    protected function tearDown(): void
    {
        foreach ($this->formIds as $id) {
            QueryUtils::sqlStatementThrowException('DELETE FROM forms WHERE id = ?', [$id]);
        }
        foreach ($this->vitalsIds as $id) {
            QueryUtils::sqlStatementThrowException('DELETE FROM form_vitals WHERE id = ?', [$id]);
        }
        $this->fixtures->removeFixtures();
        parent::tearDown();
    }

    public function testEncounterFilterKeepsOnlyThoseEncounters(): void
    {
        $pid = $this->fixtures->createTestPatient()['pid'];
        $kept = $this->fixtures->createTestEncounter($pid)['encounter'];
        $other = $this->fixtures->createTestEncounter($pid)['encounter'];
        $keptVitals = $this->addVitals($pid, $kept);
        $this->addVitals($pid, $other);

        $rows = (new CdaVitalsExportQuery())->rows($pid, [$kept]);

        self::assertSame([$keptVitals], $this->vitalsIdsOf($rows));
    }

    public function testNoEncounterFilterKeepsEveryEncounter(): void
    {
        $pid = $this->fixtures->createTestPatient()['pid'];
        $first = $this->addVitals($pid, $this->fixtures->createTestEncounter($pid)['encounter']);
        $second = $this->addVitals($pid, $this->fixtures->createTestEncounter($pid)['encounter']);

        $ids = $this->vitalsIdsOf((new CdaVitalsExportQuery())->rows($pid, []));
        sort($ids);

        self::assertSame([$first, $second], $ids);
    }

    private function addVitals(int $pid, int $encounter): int
    {
        $vitalsId = QueryUtils::sqlInsert(
            'INSERT INTO form_vitals (date, pid, user, groupname, authorized, activity, bps, bpd) VALUES (NOW(), ?, ?, ?, 1, 1, ?, ?)',
            [$pid, 'admin', 'Default', '120', '80']
        );
        $this->vitalsIds[] = $vitalsId;
        $this->formIds[] = QueryUtils::sqlInsert(
            'INSERT INTO forms (date, encounter, form_name, form_id, pid, user, groupname, authorized, deleted, formdir) VALUES (NOW(), ?, ?, ?, ?, ?, ?, 1, 0, ?)',
            [$encounter, 'Vitals', $vitalsId, $pid, 'admin', 'Default', 'vitals']
        );
        return $vitalsId;
    }

    /**
     * @param list<array<mixed>> $rows
     * @return list<int>
     */
    private function vitalsIdsOf(array $rows): array
    {
        return array_map(
            static fn (array $row): int => is_numeric($row['id']) ? (int) $row['id'] : self::fail('vitals row has no numeric id'),
            $rows,
        );
    }
}
