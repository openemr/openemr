<?php

/**
 * The download link of a finished EHI export names the document's patient id.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\EhiExporter;

use Composer\Autoload\ClassLoader;
use Document;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\EhiExporter\Bootstrap;
use OpenEMR\Modules\EhiExporter\Models\EhiExportJob;
use OpenEMR\Modules\EhiExporter\Models\EhiExportJobTask;
use OpenEMR\Modules\EhiExporter\Services\EhiExporter;
use OpenEMR\Services\Utils\SQLUpgradeService;
use OpenEMR\Tests\Support\Fixtures\UuidRegistryCleanup;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class EhiExportDownloadLinkTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../../..';
    private const MODULE = self::ROOT . '/interface/modules/custom_modules/oe-module-ehi-exporter';

    private const SCHEMA = '/docs/openemr.openemr.xml';
    private const META = '/schemaspy/schemas/openemr.meta.xml';

    /** @var array{int, int}|null the root category's rght and the category sequence, if this test installed the module */
    private static ?array $installedOver = null;
    private static ?int $createdCategory = null;
    private static string $schemaDir = '';

    private mixed $savedUserId = null;
    private mixed $savedStorage = null;
    private int $pid = 0;
    private int $jobId = 0;
    private ?int $documentId = null;

    public static function setUpBeforeClass(): void
    {
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        self::assertInstanceOf(ClassLoader::class, $loader);
        $loader->addPsr4('OpenEMR\\Modules\\EhiExporter\\', self::MODULE . '/src/');

        // A schema without relations keeps the export away from tables that other tests leave behind.
        self::$schemaDir = sys_get_temp_dir() . '/ehi-link-' . bin2hex(random_bytes(6));
        mkdir(self::$schemaDir . '/docs', 0700, true);
        mkdir(self::$schemaDir . '/schemaspy/schemas', 0700, true);
        file_put_contents(
            self::$schemaDir . self::SCHEMA,
            '<database><tables><table name="patient_data"><column name="pid"/>'
            . '<primaryKey column="id" sequenceNumberInPK="1"/></table></tables></database>'
        );
        file_put_contents(self::$schemaDir . self::META, '<schemaMeta><tables/></schemaMeta>');

        if (QueryUtils::existsTable('ehi_export_job')) {
            return;
        }
        $categoryExisted = self::category() !== 0;
        self::$installedOver = [
            self::number("SELECT rght AS n FROM categories WHERE name = 'Categories'"),
            self::number('SELECT id AS n FROM categories_seq'),
        ];
        (new SQLUpgradeService())
            ->setRenderOutputToScreen(false)
            ->setThrowExceptionOnError(true)
            ->upgradeFromSqlFile('table.sql', self::MODULE);
        QueryUtils::clearSchemaCache();
        if (!$categoryExisted) {
            self::$createdCategory = self::category();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$schemaDir !== '') {
            unlink(self::$schemaDir . self::SCHEMA);
            unlink(self::$schemaDir . self::META);
            foreach (['/docs', '/schemaspy/schemas', '/schemaspy', ''] as $dir) {
                rmdir(self::$schemaDir . $dir);
            }
            self::$schemaDir = '';
        }
        if (self::$installedOver === null) {
            return;
        }
        QueryUtils::sqlStatementThrowException(
            'DROP TABLE IF EXISTS ehi_export_job_task_patients, ehi_export_job_tasks, ehi_export_job_patients, ehi_export_job'
        );
        QueryUtils::clearSchemaCache();
        if (self::$createdCategory !== null) {
            QueryUtils::sqlStatementThrowException('DELETE FROM categories WHERE id = ?', [self::$createdCategory]);
            QueryUtils::sqlStatementThrowException(
                "UPDATE categories SET rght = ? WHERE name = 'Categories'",
                [self::$installedOver[0]]
            );
            QueryUtils::sqlStatementThrowException('UPDATE categories_seq SET id = ?', [self::$installedOver[1]]);
            self::$createdCategory = null;
        }
        self::$installedOver = null;
    }

    protected function setUp(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->savedUserId = $session->get('authUserID');
        $session->set('authUserID', 1);
        // Teardown removes the zip from the filesystem.
        $globals = OEGlobalsBag::getInstance();
        $this->savedStorage = $globals->get('document_storage_method');
        $globals->set('document_storage_method', Document::STORAGE_METHOD_FILESYSTEM);

        $this->pid = self::number('SELECT COALESCE(MAX(pid), 0) + 1 AS n FROM patient_data');
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO patient_data (pid, uuid, fname, lname, `date`) VALUES (?, ?, 'test-fixture-ehi', 'test-fixture-ehi', NOW())",
            [$this->pid, random_bytes(16)]
        );
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM ehi_export_job_tasks WHERE ehi_export_job_id = ?', [$this->jobId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM ehi_export_job WHERE ehi_export_job_id = ?', [$this->jobId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [$this->pid]);
        if ($this->documentId !== null) {
            $path = substr((new Document($this->documentId))->get_url() ?? '', strlen('file://'));
            QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$this->documentId]);
            UuidRegistryCleanup::sweepRowsAndUuidEntries('documents', 'id = ?', [$this->documentId]);
            if (is_file($path)) {
                unlink($path);
            }
        }

        OEGlobalsBag::getInstance()->set('document_storage_method', $this->savedStorage);
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        if ($this->savedUserId === null) {
            $session->remove('authUserID');
        } else {
            $session->set('authUserID', $this->savedUserId);
        }
    }

    public function testDownloadLinkCarriesThePatientIdTheDocumentIsStoredUnder(): void
    {
        $exporter = new EhiExporter(
            self::$schemaDir,
            (new Bootstrap(new EventDispatcher()))->getTwig(),
            new NullLogger()
        );
        $job = $exporter->createExportPatientJob($this->pid, false, 500);
        $this->assertInstanceOf(EhiExportJob::class, $job);
        $jobId = $job->getId();
        $this->assertIsInt($jobId);
        $this->jobId = $jobId;
        $taskId = self::number('SELECT ehi_task_id AS n FROM ehi_export_job_tasks WHERE ehi_export_job_id = ?', [$jobId]);

        $task = $exporter->runExportTask($taskId);
        $this->assertSame('completed', $task->getStatus(), (string) $task->error_message);
        $this->documentId = self::number('SELECT export_document_id AS n FROM ehi_export_job_tasks WHERE ehi_task_id = ?', [$taskId]);
        $stored = self::number('SELECT foreign_id AS n FROM documents WHERE id = ?', [$this->documentId]);

        $saved = $exporter->getExportTaskForStatusUpdate($taskId);
        $this->assertInstanceOf(EhiExportJobTask::class, $saved);

        foreach ([$task, $saved] as $shown) {
            $link = $shown->getJSON()['downloadLink'] ?? null;
            $this->assertIsString($link);
            $query = parse_url($link, PHP_URL_QUERY);
            $this->assertIsString($query);
            parse_str($query, $params);

            $this->assertArrayHasKey('retrieve', $params);
            $this->assertSame((string) $this->documentId, $params['document_id'] ?? null);
            // C_Document::retrieve_action() refuses a link without digits here or with another id.
            $this->assertSame((string) $stored, $params['patient_id'] ?? null);
        }
    }

    private static function category(): int
    {
        return self::number(
            'SELECT COALESCE(MAX(id), 0) AS n FROM categories WHERE name = ?',
            [EhiExporter::EHI_DOCUMENT_CATEGORY]
        );
    }

    /** @param list<mixed> $binds */
    private static function number(string $sql, array $binds = []): int
    {
        $value = QueryUtils::fetchSingleValue($sql, 'n', $binds);
        self::assertIsNumeric($value);
        return (int) $value;
    }
}
