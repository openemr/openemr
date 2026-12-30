<?php

/**
 * The prior authorizations report lists what is stored, and fails instead of listing nothing when its query fails.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\PriorAuthorizations;

use Juggernaut\OpenEMR\Modules\PriorAuthModule\Controller\AuthorizationService;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ListPatientAuthsTest extends TestCase
{
    private FixtureManager $patients;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 5)
            . '/interface/modules/custom_modules/oe-module-prior-authorizations/src/Controller/AuthorizationService.php';
    }

    protected function setUp(): void
    {
        $this->patients = new FixtureManager();
        $this->patients->installPatientFixtures();
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DROP TEMPORARY TABLE IF EXISTS module_prior_authorizations');
        $this->patients->removePatientFixtures();
    }

    #[Test]
    public function aStoredAuthorizationIsListedWithItsPatient(): void
    {
        // A temporary table hides the module's own table, which exists only where the module is installed.
        QueryUtils::sqlStatementThrowException(
            <<<'SQL_UPGRADE'
            CREATE TEMPORARY TABLE module_prior_authorizations (
                pid bigint,
                auth_num varchar(20),
                start_date date,
                end_date date,
                cpt text,
                init_units int
            )
            SQL_UPGRADE
        );
        $pid = QueryUtils::fetchSingleValue(
            'SELECT pid FROM patient_data WHERE pubpid LIKE ? ORDER BY pid LIMIT 1',
            'pid',
            [FixtureManager::PATIENT_FIXTURE_PUBPID_PREFIX . '%']
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO module_prior_authorizations (pid, auth_num, init_units) VALUES (?, ?, ?)',
            [$pid, 'AUTH-1', 12]
        );

        $listed = [];
        $result = (new AuthorizationService())->listPatientAuths();
        while ($row = QueryUtils::fetchArrayFromResultSet($result)) {
            if ($row['auth_num'] !== null) {
                $listed[] = [$row['mrn'], $row['auth_num'], $row['init_units']];
            }
        }

        self::assertEquals([[$pid, 'AUTH-1', 12]], $listed);
    }

    #[Test]
    public function aFailedQueryIsNotReportedAsNoAuthorizations(): void
    {
        QueryUtils::sqlStatementThrowException('CREATE TEMPORARY TABLE module_prior_authorizations (unrelated int)');

        $this->expectException(SqlQueryException::class);
        (new AuthorizationService())->listPatientAuths();
    }
}
