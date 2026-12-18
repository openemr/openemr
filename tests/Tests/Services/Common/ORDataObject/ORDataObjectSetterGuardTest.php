<?php

/**
 * DB-backed tests that ORDataObject setters accept zero and empty strings.
 *
 * Setters guarded with empty() dropped '0', 0 and '', so a field could never
 * be cleared and an activity flag could never be set to 0 (inactive). The
 * guards now use is_string()/is_numeric(). Each test saves a non-empty value
 * first, then edits it to ''/0, so it fails on the old empty() guards.
 *
 * Follow-up to #16070. Covers FormROS, FormVitals, FormSOAP, FormPriorAuth
 * and AbstractClickmapModel (via FormPainMap).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\ORDataObject;

use FormPainMap;
use FormPriorAuth;
use FormROS;
use FormSOAP;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\FormVitals;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ORDataObjectSetterGuardTest extends TestCase
{
    /** @var list<array{string, int}> table and id of each row to delete */
    private array $rows = [];

    public static function setUpBeforeClass(): void
    {
        $root = OEGlobalsBag::getInstance()->getProjectDir();
        require_once $root . '/interface/forms/ros/FormROS.class.php';
        require_once $root . '/interface/forms/prior_auth/FormPriorAuth.class.php';
        require_once $root . '/interface/forms/painmap/FormPainMap.php';
        require_once $root . '/interface/forms/soap/FormSOAP.class.php';

        // These form tables exist only where the form is installed; table.sql
        // is what installing runs. Guarded so an installed DB is left alone.
        foreach (['prior_auth' => 'form_prior_auth', 'painmap' => 'form_painmap'] as $form => $table) {
            if (!QueryUtils::existsTable($table)) {
                $install = new SQLUpgradeService();
                $install->setRenderOutputToScreen(false);
                $install->setThrowExceptionOnError(true);
                $install->upgradeFromSqlFile('table.sql', $root . '/interface/forms/' . $form);
            }
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->rows as [$table, $id]) {
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM ' . QueryUtils::escapeTableName($table) . ' WHERE id = ?',
                [$id]
            );
        }
        $this->rows = [];
    }

    #[Test]
    public function rosFeverCanBeCleared(): void
    {
        $ros = new FormROS();
        $ros->set_pid(1);
        $ros->set_fever('Yes');
        $ros->set_chills('No');
        $ros->persist();
        $id = $this->track('form_ros', $ros->get_id());

        $edit = new FormROS($id);
        $this->assertSame('Yes', $edit->get_fever());
        $edit->set_fever('');
        $edit->persist();

        $this->assertSame(['fever' => '', 'chills' => 'No'], $this->fetchRow('form_ros', $id, ['fever', 'chills']));
    }

    #[Test]
    public function vitalsActivityCanBeSetToZero(): void
    {
        $vitals = new FormVitals();
        $vitals->set_pid(1);
        $vitals->set_activity(1);
        $vitals->set_bps('120');
        $vitals->persist();
        $id = $this->track('form_vitals', $vitals->get_id());

        $edit = new FormVitals($id);
        $activity = $edit->get_activity();
        $this->assertIsNumeric($activity);
        $this->assertSame(1, (int) $activity);
        $edit->set_activity(0);
        $edit->persist();

        $this->assertSame(['activity' => 0, 'bps' => '120'], $this->fetchRow('form_vitals', $id, ['activity', 'bps']));
    }

    #[Test]
    public function soapActivityCanBeSetToZero(): void
    {
        $soap = new FormSOAP();
        $soap->set_pid(1);
        $soap->set_activity(1);
        $soap->set_assessment('Viral URI');
        $soap->persist();
        $id = $this->track('form_soap', $soap->get_id());

        $edit = new FormSOAP($id);
        $activity = $edit->get_activity();
        $this->assertIsNumeric($activity);
        $this->assertSame(1, (int) $activity);
        $edit->set_activity(0);
        $edit->persist();

        $this->assertSame(['activity' => 0, 'assessment' => 'Viral URI'], $this->fetchRow('form_soap', $id, ['activity', 'assessment']));
    }

    #[Test]
    public function priorAuthActivityCanBeSetToZero(): void
    {
        $auth = new FormPriorAuth();
        $auth->set_pid(1);
        $auth->set_activity(1);
        $auth->persist();
        $id = $this->track('form_prior_auth', $auth->get_id());

        $edit = new FormPriorAuth($id);
        $activity = $edit->get_activity();
        $this->assertIsNumeric($activity);
        $this->assertSame(1, (int) $activity);
        $edit->set_activity(0);
        $edit->persist();

        $this->assertSame(['activity' => 0], $this->fetchRow('form_prior_auth', $id, ['activity']));
    }

    #[Test]
    public function painMapActivityAndDataCanBeCleared(): void
    {
        $map = new FormPainMap();
        $map->set_pid(1);
        $map->set_activity(1);
        $map->set_data('pain map payload');
        $map->persist();
        $id = $this->track('form_painmap', $map->get_id());

        $edit = new FormPainMap((string) $id);
        $activity = $edit->get_activity();
        $this->assertIsNumeric($activity);
        $this->assertSame(1, (int) $activity);
        $this->assertSame('pain map payload', $edit->get_data());
        $edit->set_activity(0);
        $edit->set_data('');
        $edit->persist();

        $this->assertSame(['activity' => 0, 'data' => ''], $this->fetchRow('form_painmap', $id, ['activity', 'data']));
    }

    private function track(string $table, mixed $id): int
    {
        $this->assertIsNumeric($id);
        $id = (int) $id;
        $this->rows[] = [$table, $id];
        return $id;
    }

    /**
     * @param non-empty-list<string> $columns
     * @return array<mixed>
     */
    private function fetchRow(string $table, int $id, array $columns): array
    {
        $select = implode(', ', array_map(fn(string $column): string => QueryUtils::escapeColumnName($column, [$table]), $columns));
        $row = QueryUtils::querySingleRow('SELECT ' . $select . ' FROM ' . QueryUtils::escapeTableName($table) . ' WHERE id = ?', [$id]);
        $this->assertIsArray($row);
        return $row;
    }
}
