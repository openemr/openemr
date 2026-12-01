<?php

/**
 * Database tests for saving an EHI export job and its tasks: a job or task
 * with no patients is committed, and no transaction is left open.
 *
 * Both inserts used to commit only after adding patients, so a job or task
 * with none left its transaction open.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\EhiExporter;

use ADODB_mysqli_log;
use Composer\Autoload\ClassLoader;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\EhiExporter\Models\EhiExportJob;
use OpenEMR\Modules\EhiExporter\Models\EhiExportJobTask;
use OpenEMR\Modules\EhiExporter\Services\EhiExportJobService;
use OpenEMR\Modules\EhiExporter\Services\EhiExportJobTaskService;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\TestCase;

final class EhiExportInsertTransactionTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-ehi-exporter';

    /** Marks the fixture jobs (an unusual size limit), so cleanup removes only those. */
    private const DOCUMENT_LIMIT_SIZE = 4242;

    private mixed $previousUserId = null;

    public static function setUpBeforeClass(): void
    {
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4('OpenEMR\\Modules\\EhiExporter\\', self::root() . self::MODULE_DIR . '/src/');

        // The module's tables exist only where it is installed; table.sql is
        // what installing runs, and every statement in it is guarded.
        if (!QueryUtils::existsTable('ehi_export_job')) {
            $install = new SQLUpgradeService();
            $install->setRenderOutputToScreen(false);
            $install->setThrowExceptionOnError(true);
            $install->upgradeFromSqlFile('table.sql', self::root() . self::MODULE_DIR);
        }
    }

    protected function setUp(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->previousUserId = $session->get('authUserID');
        // The job records the user who started it.
        $session->set('authUserID', 1);
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUserID', $this->previousUserId);
        $this->cleanUp();
    }

    public function testAJobAndTaskWithNoPatientsAreCommitted(): void
    {
        $job = new EhiExportJob();
        $job->uuid = random_bytes(16);
        $job->setDocumentLimitSize(self::DOCUMENT_LIMIT_SIZE);
        (new EhiExportJobService())->insert($job);

        $this->assertSame(0, self::database()->transactionDepth(), 'the job insert leaves no transaction open');
        $this->assertIsInt($job->getId());

        $task = new EhiExportJobTask();
        $task->ehi_export_job_id = $job->getId();
        (new EhiExportJobTaskService())->insert($task);

        $this->assertSame(0, self::database()->transactionDepth(), 'the task insert leaves no transaction open');
        $this->assertSame(
            1,
            QueryUtils::fetchSingleValue(
                'SELECT COUNT(*) AS `tasks` FROM `ehi_export_job_tasks` WHERE `ehi_export_job_id` = ?',
                'tasks',
                [$job->getId()]
            )
        );
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE t FROM `ehi_export_job_tasks` AS t JOIN `ehi_export_job` AS j USING (`ehi_export_job_id`) WHERE j.`document_limit_size` = ?',
            [self::DOCUMENT_LIMIT_SIZE]
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM `ehi_export_job` WHERE `document_limit_size` = ?', [self::DOCUMENT_LIMIT_SIZE]);
    }

    private static function database(): ADODB_mysqli_log
    {
        $adodb = OEGlobalsBag::getInstance()->get('adodb');
        $database = is_array($adodb) ? ($adodb['db'] ?? null) : null;
        self::assertInstanceOf(ADODB_mysqli_log::class, $database);
        return $database;
    }

    private static function root(): string
    {
        return dirname(__DIR__, 5);
    }
}
