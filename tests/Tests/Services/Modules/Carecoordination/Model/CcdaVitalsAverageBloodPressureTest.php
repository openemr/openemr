<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc. <https://opencoreemr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\CareCoordination\Model;

use Carecoordination\Model\EncounterccdadispatchTable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Tests\Fixtures\FunctionalStatusFixtureManager;
use PHPUnit\Framework\TestCase;

/**
 * DB-backed test that the C-CDA average blood pressure covers only the
 * vitals the document exports.
 */
final class CcdaVitalsAverageBloodPressureTest extends TestCase
{
    private FunctionalStatusFixtureManager $fixtures;

    /** @var list<int> */
    private array $vitalsIds = [];

    /** @var list<int> */
    private array $formIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        // The provenance author needs a users.uuid, which a fresh install leaves empty.
        UuidRegistry::populateAllMissingUuids(false);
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

    public function testFilteredExportAveragesOnlyTheExportedEncounter(): void
    {
        [$pid, $kept] = $this->seedTwoEncounters();

        $table = new EncounterccdadispatchTable();
        $table->setOptions($pid, $kept, []);

        // MAP of 120/80 alone: (120 + 2 * 80) / 3.
        self::assertSame(['93.3'], $this->averages($table->getVitals($pid)));
    }

    public function testUnfilteredExportAveragesEveryEncounter(): void
    {
        [$pid] = $this->seedTwoEncounters();

        $table = new EncounterccdadispatchTable();
        $table->setOptions($pid, null, []);

        // MAP of the mean 150/100: (150 + 2 * 100) / 3, on both rows.
        self::assertSame(['116.7', '116.7'], $this->averages($table->getVitals($pid)));
    }

    /**
     * @return array{int, int} the patient id and the 120/80 encounter
     */
    private function seedTwoEncounters(): array
    {
        $pid = $this->fixtures->createTestPatient()['pid'];
        $kept = $this->fixtures->createTestEncounter($pid)['encounter'];
        $other = $this->fixtures->createTestEncounter($pid)['encounter'];
        $this->addVitals($pid, $kept, '120', '80');
        $this->addVitals($pid, $other, '180', '120');
        return [$pid, $kept];
    }

    private function addVitals(int $pid, int $encounter, string $bps, string $bpd): void
    {
        $vitalsId = QueryUtils::sqlInsert(
            'INSERT INTO form_vitals (date, pid, user, groupname, authorized, activity, bps, bpd) VALUES (NOW(), ?, ?, ?, 1, 1, ?, ?)',
            [$pid, 'admin', 'Default', $bps, $bpd]
        );
        $this->vitalsIds[] = $vitalsId;
        $this->formIds[] = QueryUtils::sqlInsert(
            'INSERT INTO forms (date, encounter, form_name, form_id, pid, user, groupname, authorized, deleted, formdir) VALUES (NOW(), ?, ?, ?, ?, ?, ?, 1, 0, ?)',
            [$encounter, 'Vitals', $vitalsId, $pid, 'admin', 'Default', 'vitals']
        );
    }

    /**
     * @return list<string> the bp_avg value of each exported vitals row
     */
    private function averages(string $vitalsXml): array
    {
        $dom = new DOMDocument();
        self::assertTrue($dom->loadXML($vitalsXml), 'getVitals() must return well-formed XML');
        $nodes = (new DOMXPath($dom))->query('/vitals_list/vitals/bp_avg');
        self::assertNotFalse($nodes);
        $values = [];
        foreach ($nodes as $node) {
            self::assertInstanceOf(DOMElement::class, $node);
            $values[] = $node->textContent;
        }
        return $values;
    }
}
