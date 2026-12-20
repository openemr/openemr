<?php

/**
 * An EHI export job or task with no patient IDs is committed when it is inserted.
 *
 * insert() committed its transaction only inside the branch that adds the
 * patient join rows, so a job or task without patients left the connection
 * in an open transaction with autocommit off. Another connection never saw
 * the row, and it was lost when the request ended.
 *
 * A job that gets no tasks is saved as failed, not left as processing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\EhiExporter;

use Composer\Autoload\ClassLoader;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\EhiExporter\Bootstrap;
use OpenEMR\Modules\EhiExporter\Models\EhiExportJob;
use OpenEMR\Modules\EhiExporter\Models\EhiExportJobTask;
use OpenEMR\Modules\EhiExporter\Services\EhiExporter;
use OpenEMR\Modules\EhiExporter\Services\EhiExportJobService;
use OpenEMR\Modules\EhiExporter\Services\EhiExportJobTaskService;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class EhiExportInsertCommitTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-ehi-exporter';

    /** @var list<int> */
    private array $jobIds = [];

    private Connection $other;

    /** The module's tables, children first, so they can be dropped in this order. */
    private const MODULE_TABLES = ['ehi_export_job_task_patients', 'ehi_export_job_tasks', 'ehi_export_job_patients', 'ehi_export_job'];

    private const DOCUMENT_CATEGORY = 'EHI Export Zip File';

    /** @var list<string> the tables setUpBeforeClass() created, dropped after the class */
    private static array $createdTables = [];

    /**
     * What table.sql's category insert changes, saved before setup ran it, or
     * null if the category was already there.
     *
     * @var array{rght: int, seq: int}|null
     */
    private static ?array $categoryState = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4('OpenEMR\\Modules\\EhiExporter\\', self::root() . self::MODULE_DIR . '/src/');

        // The module's tables exist only where it is installed; table.sql is
        // what installing runs, and every statement in it is guarded. Note
        // what it will add, so tearDownAfterClass() can take exactly that out.
        $missing = array_values(array_filter(self::MODULE_TABLES, static fn(string $table): bool => !QueryUtils::existsTable($table)));
        if ($missing === []) {
            return;
        }
        if (!self::categoryExists()) {
            $rght = QueryUtils::fetchSingleValue("SELECT `rght` FROM `categories` WHERE `name` = 'Categories'", 'rght');
            $seq = QueryUtils::fetchSingleValue('SELECT `id` FROM `categories_seq`', 'id');
            self::assertIsNumeric($rght);
            self::assertIsNumeric($seq);
            self::$categoryState = ['rght' => (int) $rght, 'seq' => (int) $seq];
        }
        self::$createdTables = $missing;

        $install = new SQLUpgradeService();
        $install->setRenderOutputToScreen(false);
        $install->setThrowExceptionOnError(true);
        $install->upgradeFromSqlFile('table.sql', self::root() . self::MODULE_DIR);
    }

    public static function tearDownAfterClass(): void
    {
        // Leave the database as it was: take out only what setup added.
        foreach (self::$createdTables as $table) {
            QueryUtils::sqlStatementThrowException('DROP TABLE IF EXISTS ' . QueryUtils::escapeTableName($table));
        }
        self::$createdTables = [];

        $state = self::$categoryState;
        if ($state !== null && self::categoryExists()) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `categories` WHERE `name` = ?', [self::DOCUMENT_CATEGORY]);
            QueryUtils::sqlStatementThrowException("UPDATE `categories` SET `rght` = ? WHERE `name` = 'Categories'", [$state['rght']]);
            QueryUtils::sqlStatementThrowException('UPDATE `categories_seq` SET `id` = ?', [$state['seq']]);
        }
        self::$categoryState = null;
        parent::tearDownAfterClass();
    }

    private static function categoryExists(): bool
    {
        $count = QueryUtils::fetchSingleValue('SELECT COUNT(*) AS `n` FROM `categories` WHERE `name` = ?', 'n', [self::DOCUMENT_CATEGORY]);
        self::assertIsNumeric($count);
        return (int) $count > 0;
    }

    protected function setUp(): void
    {
        parent::setUp();
        // A second connection sees only what the first has committed.
        $options = DatabaseConnectionOptions::forSite(OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'));
        $this->other = DriverManager::getConnection($options->toDbalParams());
    }

    protected function tearDown(): void
    {
        $this->other->close();
        foreach ($this->jobIds as $jobId) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `ehi_export_job_tasks` WHERE `ehi_export_job_id` = ?', [$jobId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `ehi_export_job` WHERE `ehi_export_job_id` = ?', [$jobId]);
        }
        parent::tearDown();
    }

    public function testJobWithNoPatientsIsCommitted(): void
    {
        $jobId = $this->insertJob();

        $this->assertSame(
            1,
            $this->countFromOtherConnection('SELECT COUNT(*) FROM `ehi_export_job` WHERE `ehi_export_job_id` = ?', $jobId),
        );
    }

    public function testTaskWithNoPatientsIsCommitted(): void
    {
        $task = new EhiExportJobTask();
        $task->ehi_export_job_id = $this->insertJob();
        $this->assertFalse($task->hasPatientIds());
        (new EhiExportJobTaskService())->insert($task);
        $taskId = $task->getId();
        $this->assertIsInt($taskId);

        $this->assertSame(
            1,
            $this->countFromOtherConnection('SELECT COUNT(*) FROM `ehi_export_job_tasks` WHERE `ehi_task_id` = ?', $taskId),
        );
    }

    /**
     * @return array<string, array{bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function includePatientDocumentsProvider(): array
    {
        return [
            'documents excluded' => [false],
            'documents included' => [true],
        ];
    }

    #[DataProvider('includePatientDocumentsProvider')]
    public function testJobThatGetsNoTasksIsSavedAsFailed(bool $includePatientDocuments): void
    {
        // With no patients (an empty patient_data table) no task is created.
        // createExportPatientPopulationJob() returns such a job without
        // updating it, so createJobForRequest() has to save the failure.
        $exporter = new EhiExporter('', new Environment(new ArrayLoader()));
        $createJob = new ReflectionMethod(EhiExporter::class, 'createJobForRequest');
        $patientPids = [];
        $job = $this->asUser(static fn(): mixed => $createJob->invokeArgs($exporter, [&$patientPids, $includePatientDocuments, 500]));
        $this->assertInstanceOf(EhiExportJob::class, $job);
        $jobId = $job->getId();
        $this->assertIsInt($jobId);
        $this->jobIds[] = $jobId;

        $this->assertSame(
            'failed',
            $this->other->fetchOne('SELECT `status` FROM `ehi_export_job` WHERE `ehi_export_job_id` = ?', [$jobId]),
        );
    }

    public function testTasksPageShowsTheFailureForAJobWithNoTasks(): void
    {
        $failed = $this->asUser(static fn(): EhiExportJob => new EhiExportJob());
        $failed->setStatus('failed');
        $processing = $this->asUser(static fn(): EhiExportJob => new EhiExportJob());

        $this->assertStringContainsString('no patients were found to export', $this->renderTasksPage($failed));
        $this->assertStringNotContainsString('no patients were found to export', $this->renderTasksPage($processing));
    }

    private function renderTasksPage(EhiExportJob $job): string
    {
        $twig = (new Bootstrap(new EventDispatcher()))->getTwig();

        // The page embeds a CSRF token, so the session needs a key; restore it after.
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $hadKey = $session->has('csrf_private_key');
        $priorKey = $session->get('csrf_private_key');
        CsrfUtils::setupCsrfKey($session);
        try {
            return $twig->render('oe-module-ehi-exporter/ehi-exporter-tasks.html.twig', [
                'job' => $job,
                'assetPath' => '/assets/',
                'postUrl' => '/index.php',
            ]);
        } finally {
            if ($hadKey) {
                $session->set('csrf_private_key', $priorKey);
            } else {
                $session->remove('csrf_private_key');
            }
        }
    }

    /**
     * @return int the new job's id
     */
    private function insertJob(): int
    {
        $job = $this->asUser(static fn(): EhiExportJob => new EhiExportJob());
        $job->uuid = random_bytes(16);
        $job->include_patient_documents = false;
        $job->setDocumentLimitSize(1024);
        $this->assertFalse($job->hasPatientIds());

        (new EhiExportJobService())->insert($job);
        $jobId = $job->getId();
        $this->assertIsInt($jobId);
        $this->jobIds[] = $jobId;
        return $jobId;
    }

    /**
     * Runs $action with a user in the session, as EhiExportJob's constructor
     * reads it. The tests share the session: restore whatever was there before.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     */
    private function asUser(callable $action): mixed
    {
        $userId = QueryUtils::fetchSingleValue('SELECT MIN(`id`) AS `id` FROM `users`', 'id');
        $this->assertIsNumeric($userId);

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $hadAuthUserId = $session->has('authUserID');
        $priorAuthUserId = $session->get('authUserID');
        $session->set('authUserID', (int) $userId);
        try {
            return $action();
        } finally {
            if ($hadAuthUserId) {
                $session->set('authUserID', $priorAuthUserId);
            } else {
                $session->remove('authUserID');
            }
        }
    }

    private function countFromOtherConnection(string $sql, int $id): int
    {
        $count = $this->other->fetchOne($sql, [$id]);
        $this->assertIsNumeric($count);
        return (int) $count;
    }

    private static function root(): string
    {
        return dirname(__DIR__, 5);
    }
}
