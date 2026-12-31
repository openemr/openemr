<?php

/**
 * A failed EHI export task is saved as failed and leaves no exported patient
 * data in the server's temporary directories.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\EhiExporter;

use Composer\Autoload\ClassLoader;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\EhiExporter\Bootstrap;
use OpenEMR\Modules\EhiExporter\Models\EhiExportJob;
use OpenEMR\Modules\EhiExporter\Models\EhiExportJobTask;
use OpenEMR\Modules\EhiExporter\Services\EhiExporter;
use OpenEMR\Services\Utils\SQLUpgradeService;
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class EhiExportFailureCleanupTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-ehi-exporter';

    private const DOCUMENT_CATEGORY = 'EHI Export Zip File';

    private const HIDDEN_CATEGORY = 'EHI Export Zip File (hidden by a test)';

    /** Children first, so they can be dropped in this order. */
    private const MODULE_TABLES = ['ehi_export_job_task_patients', 'ehi_export_job_tasks', 'ehi_export_job_patients', 'ehi_export_job'];

    /** @var list<string> the tables setUpBeforeClass() created */
    private static array $createdTables = [];

    /**
     * What table.sql's category insert changes, or null if the category was already there.
     *
     * @var array{rght: int, seq: int}|null
     */
    private static ?array $categoryState = null;

    private FixtureManager $fixtures;

    private Filesystem $filesystem;

    private mixed $priorStorageMethod;

    private mixed $priorAuthUserId;

    /** @var list<string> */
    private array $priorTemporaryPaths;

    /** @var list<int> */
    private array $jobIds = [];

    private int $pid;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        self::assertInstanceOf(ClassLoader::class, $loader);
        $loader->addPsr4('OpenEMR\\Modules\\EhiExporter\\', self::root() . self::MODULE_DIR . '/src/');

        // table.sql is what installing the module runs, and every statement in it is guarded.
        $missing = array_values(array_filter(self::MODULE_TABLES, static fn(string $table): bool => !QueryUtils::existsTable($table)));
        if ($missing === []) {
            return;
        }
        if (self::countCategories() === 0) {
            self::$categoryState = [
                'rght' => self::fetchInt('SELECT `rght` AS `n` FROM `categories` WHERE `name` = ?', ['Categories']),
                'seq' => self::fetchInt('SELECT `id` AS `n` FROM `categories_seq`'),
            ];
        }
        self::$createdTables = $missing;

        $install = new SQLUpgradeService();
        $install->setRenderOutputToScreen(false);
        $install->setThrowExceptionOnError(true);
        $install->upgradeFromSqlFile('table.sql', self::root() . self::MODULE_DIR);
        QueryUtils::clearSchemaCache();
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$createdTables as $table) {
            QueryUtils::sqlStatementThrowException('DROP TABLE IF EXISTS ' . QueryUtils::escapeTableName($table));
        }
        self::$createdTables = [];
        QueryUtils::clearSchemaCache();

        $state = self::$categoryState;
        if ($state !== null) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `categories` WHERE `name` = ?', [self::DOCUMENT_CATEGORY]);
            QueryUtils::sqlStatementThrowException('UPDATE `categories` SET `rght` = ? WHERE `name` = ?', [$state['rght'], 'Categories']);
            QueryUtils::sqlStatementThrowException('UPDATE `categories_seq` SET `id` = ?', [$state['seq']]);
        }
        self::$categoryState = null;
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->filesystem = new Filesystem();
        $this->priorTemporaryPaths = self::temporaryPaths();

        $globals = OEGlobalsBag::getInstance();
        // Keep saved documents on disk, where deleteJob() can remove them.
        $this->priorStorageMethod = $globals->get('document_storage_method');
        $globals->set('document_storage_method', 0);

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->priorAuthUserId = $session->get('authUserID');
        $session->set('authUserID', self::fetchInt('SELECT MIN(`id`) AS `n` FROM `users`'));

        $this->fixtures = new FixtureManager();
        $this->fixtures->installPatientFixtures();
        $this->pid = self::fetchInt(
            'SELECT MIN(`pid`) AS `n` FROM `patient_data` WHERE `pubpid` LIKE ?',
            [FixtureManager::PATIENT_FIXTURE_PUBPID_PREFIX . '%'],
        );
    }

    protected function tearDown(): void
    {
        try {
            QueryUtils::sqlStatementThrowException(
                'UPDATE `categories` SET `name` = ? WHERE `name` = ?',
                [self::DOCUMENT_CATEGORY, self::HIDDEN_CATEGORY],
            );
            foreach ($this->jobIds as $jobId) {
                $this->deleteJob($jobId);
            }
            $this->fixtures->removePatientFixtures();
        } finally {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            if ($this->priorAuthUserId === null) {
                $session->remove('authUserID');
            } else {
                $session->set('authUserID', $this->priorAuthUserId);
            }
            OEGlobalsBag::getInstance()->set('document_storage_method', $this->priorStorageMethod);
            $this->filesystem->remove($this->newTemporaryPaths());
            parent::tearDown();
        }
    }

    public function testTaskFailsCleanlyWhenItsDocumentCannotBeSaved(): void
    {
        $this->hideDocumentCategory();
        $exporter = $this->exporter();

        $task = $exporter->runExportTask($this->createTask($exporter));

        $this->assertSavedAsFailed($task);
        $this->assertNoExportedDataIsLeft();
    }

    public function testTaskFailsCleanlyWhenItsZipCannotBeCompleted(): void
    {
        // Without the README template the export stops after the patient data is in the open archive.
        $exporter = $this->exporter(twig: new Environment(new ArrayLoader()));

        $task = $exporter->runExportTask($this->createTask($exporter));

        $this->assertSavedAsFailed($task);
        $this->assertNoExportedDataIsLeft();
    }

    public function testRetryOfAFailedTaskCompletesAndClearsTheError(): void
    {
        $this->hideDocumentCategory();
        $exporter = $this->exporter();
        $taskId = $this->createTask($exporter);
        $this->assertSavedAsFailed($exporter->runExportTask($taskId));
        $this->showDocumentCategory();

        $task = $exporter->runExportTask($taskId);

        $this->assertNull($task->error_message);
        $this->assertSame('completed', $task->getStatus());
        $this->assertSame(['status' => 'completed', 'error_message' => null], $this->savedTask($taskId));
        $this->assertNoExportedDataIsLeft();
    }

    public function testCompletedTaskStaysCompletedWhenCleanupFails(): void
    {
        $filesystem = new class extends Filesystem {
            public int $failures = 0;

            /**
             * Fails the first time, then works, so the directory is still removed when PHPUnit ends.
             *
             * @param string|iterable<mixed> $files
             */
            public function remove(string|iterable $files): void
            {
                if ($this->failures === 0) {
                    $this->failures++;
                    throw new IOException('Cannot remove');
                }
                parent::remove($files);
            }
        };
        $exporter = $this->exporter(filesystem: $filesystem);
        $taskId = $this->createTask($exporter);

        $task = $exporter->runExportTask($taskId);

        $this->assertSame(1, $filesystem->failures);
        $this->assertNull($task->error_message);
        $this->assertSame('completed', $task->getStatus());
        $this->assertSame(['status' => 'completed', 'error_message' => null], $this->savedTask($taskId));
    }

    public function testExportedDataIsKeptInOnePrivateDirectory(): void
    {
        $filesystem = new class extends Filesystem {
            /** @var list<array{mode: string, extensions: list<string>}> what each removed directory held */
            public array $removed = [];

            /** @param string|iterable<mixed> $files */
            public function remove(string|iterable $files): void
            {
                if (is_string($files) && is_dir($files)) {
                    $extensions = [];
                    foreach ((new Finder())->in($files)->files() as $file) {
                        $extensions[$file->getExtension()] = $file->getExtension();
                    }
                    sort($extensions);
                    $this->removed[] = ['mode' => decoct(fileperms($files) & 0777), 'extensions' => $extensions];
                }
                parent::remove($files);
            }
        };
        $exporter = $this->exporter(filesystem: $filesystem);

        $task = $exporter->runExportTask($this->createTask($exporter));

        $this->assertNull($task->error_message);
        $this->assertSame('completed', $task->getStatus());
        $this->assertSame([['mode' => '700', 'extensions' => ['csv', 'zip']]], $filesystem->removed);
        $this->assertNoExportedDataIsLeft();
    }

    /**
     * GROUPS is a reserved word in MySQL 8, where a query that does not quote it fails. MariaDB accepts it unquoted.
     */
    public function testExportIncludesOnlyTheGroupMembershipsOfLinkedStaff(): void
    {
        $member = QueryUtils::fetchRecords('SELECT `name`, `user` FROM `groups` ORDER BY `id` LIMIT 1')[0] ?? null;
        $this->assertIsArray($member);
        $this->assertIsString($member['user']);
        $title = 'EHI export test';
        $unrelated = 'ehi-export-test-unrelated';
        $filesystem = new class extends Filesystem {
            /** @var array<string, string> the exported files, by name */
            public array $csv = [];

            /** @param string|iterable<mixed> $files */
            public function remove(string|iterable $files): void
            {
                if (is_string($files) && is_dir($files)) {
                    foreach ((new Finder())->in($files)->files()->name('*.csv') as $file) {
                        $this->csv[$file->getBasename()] = ServiceContainer::getCrypto()->decryptFromFilesystem($file->getContents());
                    }
                }
                parent::remove($files);
            }
        };
        $exporter = $this->exporter(filesystem: $filesystem);

        try {
            QueryUtils::sqlStatementThrowException('INSERT INTO `users` (`username`, `lname`) VALUES (?, ?)', [$unrelated, $title]);
            QueryUtils::sqlStatementThrowException('INSERT INTO `groups` (`name`, `user`) VALUES (?, ?)', [$member['name'], $unrelated]);
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO `lists` (`type`, `title`, `pid`, `user`, `groupname`) VALUES (?, ?, ?, ?, ?)',
                ['medical_problem', $title, $this->pid, $member['user'], $member['name']],
            );
            $task = $exporter->runExportTask($this->createTask($exporter));
        } finally {
            QueryUtils::sqlStatementThrowException('DELETE FROM `lists` WHERE `pid` = ? AND `title` = ?', [$this->pid, $title]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `groups` WHERE `user` = ?', [$unrelated]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `users` WHERE `username` = ?', [$unrelated]);
        }

        $this->assertNull($task->error_message);
        $this->assertSame('completed', $task->getStatus());
        foreach (['groups.csv', 'users.csv'] as $name) {
            $this->assertArrayHasKey($name, $filesystem->csv);
            $this->assertStringContainsString($member['user'], $filesystem->csv[$name]);
            $this->assertStringNotContainsString($unrelated, $filesystem->csv[$name]);
        }
    }

    private function exporter(?Environment $twig = null, ?Filesystem $filesystem = null): EhiExporter
    {
        return new EhiExporter(
            self::root() . '/Documentation/EHI_Export',
            $twig ?? (new Bootstrap(new EventDispatcher()))->getTwig(),
            new NullLogger(),
            $filesystem ?? $this->filesystem,
        );
    }

    private function createTask(EhiExporter $exporter): int
    {
        $job = $exporter->createExportPatientJob($this->pid, false, 500);
        $this->assertInstanceOf(EhiExportJob::class, $job);
        $jobId = $job->getId();
        $this->assertIsInt($jobId);
        $this->jobIds[] = $jobId;
        return self::fetchInt('SELECT `ehi_task_id` AS `n` FROM `ehi_export_job_tasks` WHERE `ehi_export_job_id` = ?', [$jobId]);
    }

    private function hideDocumentCategory(): void
    {
        $this->assertGreaterThan(0, self::countCategories());
        QueryUtils::sqlStatementThrowException(
            'UPDATE `categories` SET `name` = ? WHERE `name` = ?',
            [self::HIDDEN_CATEGORY, self::DOCUMENT_CATEGORY],
        );
    }

    private function showDocumentCategory(): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `categories` SET `name` = ? WHERE `name` = ?',
            [self::DOCUMENT_CATEGORY, self::HIDDEN_CATEGORY],
        );
    }

    private function assertSavedAsFailed(EhiExportJobTask $task): void
    {
        $this->assertSame('failed', $task->getStatus());
        $this->assertIsString($task->error_message);
        $this->assertNotSame('', $task->error_message);
        // ehi-exporter.js reads the message from this key.
        $this->assertSame($task->error_message, $task->getJSON()['error_message'] ?? null);
        $taskId = $task->getId();
        $this->assertIsInt($taskId);
        $this->assertSame(['status' => 'failed', 'error_message' => $task->error_message], $this->savedTask($taskId));
    }

    private function assertNoExportedDataIsLeft(): void
    {
        $this->assertSame([], $this->newTemporaryPaths(), 'The export left patient data behind.');
    }

    /**
     * @return array<mixed>
     */
    private function savedTask(int $taskId): array
    {
        $rows = QueryUtils::fetchRecords('SELECT `status`, `error_message` FROM `ehi_export_job_tasks` WHERE `ehi_task_id` = ?', [$taskId]);
        $this->assertCount(1, $rows);
        return $rows[0];
    }

    private function deleteJob(int $jobId): void
    {
        $documentIds = QueryUtils::fetchTableColumn(
            'SELECT `export_document_id` FROM `ehi_export_job_tasks` WHERE `ehi_export_job_id` = ? AND `export_document_id` IS NOT NULL',
            'export_document_id',
            [$jobId],
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM `ehi_export_job_tasks` WHERE `ehi_export_job_id` = ?', [$jobId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `ehi_export_job` WHERE `ehi_export_job_id` = ?', [$jobId]);
        foreach ($documentIds as $documentId) {
            $url = QueryUtils::fetchSingleValue('SELECT `url` FROM `documents` WHERE `id` = ?', 'url', [$documentId]);
            $this->assertIsString($url);
            $file = str_replace('file://', '', $url);
            $this->filesystem->remove($file);
            if (!(new Finder())->in(dirname($file))->hasResults()) {
                $this->filesystem->remove(dirname($file));
            }
            QueryUtils::sqlStatementThrowException(
                'DELETE `r` FROM `uuid_registry` AS `r` INNER JOIN `documents` AS `d` ON `r`.`uuid` IN (`d`.`uuid`, `d`.`drive_uuid`) WHERE `d`.`id` = ?',
                [$documentId],
            );
            QueryUtils::sqlStatementThrowException('DELETE FROM `categories_to_documents` WHERE `document_id` = ?', [$documentId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `documents` WHERE `id` = ?', [$documentId]);
        }
    }

    /**
     * @return list<string>
     */
    private function newTemporaryPaths(): array
    {
        return array_values(array_diff(self::temporaryPaths(), $this->priorTemporaryPaths));
    }

    /**
     * @return list<string>
     */
    private static function temporaryPaths(): array
    {
        $found = (new Finder())->in(sys_get_temp_dir())->depth(0)->name('ehi-export-*')->ignoreUnreadableDirs();
        return array_map(strval(...), array_keys(iterator_to_array($found)));
    }

    private static function countCategories(): int
    {
        return self::fetchInt('SELECT COUNT(*) AS `n` FROM `categories` WHERE `name` = ?', [self::DOCUMENT_CATEGORY]);
    }

    /**
     * @param list<int|string> $binds
     */
    private static function fetchInt(string $sql, array $binds = []): int
    {
        $value = QueryUtils::fetchSingleValue($sql, 'n', $binds);
        self::assertIsNumeric($value);
        return (int) $value;
    }

    private static function root(): string
    {
        return dirname(__DIR__, 5);
    }
}
