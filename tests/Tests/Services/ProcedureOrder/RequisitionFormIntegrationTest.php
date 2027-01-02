<?php

/**
 * The lab requisition functions save the requisition with its order, or throw.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\ProcedureOrder;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Document;
use OpenEMR\Services\ProcedureOrder\RequisitionException;
use OpenEMR\Tests\Fixtures\ProcedureOrderFixtureManager;
use OpenEMR\Tests\Fixtures\ProcedureProviderFixtureManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RequisitionFormIntegrationTest extends TestCase
{
    private ProcedureOrderFixtureManager $orderFixtures;

    private int $orderId = 0;

    private int $patientId = 0;

    private mixed $previousConfig;

    private mixed $previousStorageMethod;

    /** @var array<mixed> */
    private array $previousRequest;

    public static function setUpBeforeClass(): void
    {
        $tools = OEGlobalsBag::getInstance()->getProjectDir() . '/interface/procedure_tools';
        require_once $tools . '/labcorp/ereq_form.php';
        require_once $tools . '/ereqs/ereq_universal_form.php';
    }

    protected function setUp(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $this->previousConfig = $globals->get('oer_config');
        $this->previousStorageMethod = $globals->get('document_storage_method');
        $globals->set('document_storage_method', Document::STORAGE_METHOD_FILESYSTEM);
        $this->previousRequest = $_REQUEST;
        $_REQUEST['debug'] = '';
        $this->orderFixtures = new ProcedureOrderFixtureManager(null, null, new ProcedureProviderFixtureManager());
        $this->orderFixtures->installFixtures();
        $this->orderId = $this->orderFixtures->getInstalledOrderIds()[0] ?? 0;
        $patientId = QueryUtils::fetchSingleValue(
            'SELECT patient_id FROM procedure_order WHERE procedure_order_id = ?',
            'patient_id',
            [$this->orderId]
        );
        self::assertIsNumeric($patientId, 'the fixture order has a patient');
        $this->patientId = (int) $patientId;
    }

    protected function tearDown(): void
    {
        foreach ($this->documents() as $document) {
            self::assertIsString($document['url']);
            unlink(substr($document['url'], strlen('file://')));
            QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$document['id']]);
            QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [$document['id']]);
        }
        $this->orderFixtures->removeFixtures();
        $globals = OEGlobalsBag::getInstance();
        $globals->set('oer_config', $this->previousConfig);
        $globals->set('document_storage_method', $this->previousStorageMethod);
        $_REQUEST = $this->previousRequest;
    }

    /**
     * @return array<string, array{\Closure(int, int, bool): void}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function formProvider(): array
    {
        return [
            'labcorp' => [static fn(int $pid, int $order, bool $save) => labcorp_ereqForm($pid, 0, $order, doDoc: $save)],
            'universal' => [static fn(int $pid, int $order, bool $save) => universal_ereqForm($pid, 0, $order, doDoc: $save)],
        ];
    }

    /**
     * The fixture order has a procedure without its own diagnosis, which once stopped the requisition.
     *
     * @param \Closure(int, int, bool): void $form
     */
    #[Test]
    #[DataProvider('formProvider')]
    public function theRequisitionIsSavedWithItsOrder(\Closure $form): void
    {
        $form($this->patientId, $this->orderId, true);

        $documents = $this->documents();
        self::assertCount(1, $documents);
        self::assertSame('application/pdf', $documents[0]['mimetype']);
        self::assertEquals($this->patientId, $documents[0]['foreign_id']);
        // A site may have its own LabCorp category, which comes first.
        $category = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT name
            FROM categories
            WHERE name IN ('LabCorp', 'Lab Report')
            ORDER BY name = 'LabCorp' DESC
            LIMIT 1
            SQL,
            'name'
        );
        self::assertIsString($category);
        self::assertSame($category, $documents[0]['category']);
        self::assertNotEmpty($documents[0]['documentationOf'], "the order form's link to the requisition has a name");
    }

    /**
     * @param \Closure(int, int, bool): void $form
     */
    #[Test]
    #[DataProvider('formProvider')]
    public function aRequisitionThatCannotBeStoredIsReported(\Closure $form): void
    {
        // No folder can be made inside a regular file.
        OEGlobalsBag::getInstance()->set('oer_config', ['documents' => ['repository' => __FILE__ . '/']]);

        try {
            @$form($this->patientId, $this->orderId, true);
            self::fail('The failure was not reported');
        } catch (RequisitionException $e) {
            self::assertSame('Could not save the requisition document', $e->getMessage());
        }
        self::assertSame([], $this->documents());
    }

    /**
     * @param \Closure(int, int, bool): void $form
     */
    #[Test]
    #[DataProvider('formProvider')]
    public function aRequisitionThatCannotBeCreatedIsReportedWithoutItsDetails(\Closure $form): void
    {
        // mPDF refuses HTML longer than this limit.
        $previousLimit = ini_set('pcre.backtrack_limit', '1000');
        self::assertIsString($previousLimit);

        $this->expectOutputString('');
        $this->expectExceptionObject(new RequisitionException('Could not create the requisition'));
        try {
            $form($this->patientId, $this->orderId, false);
        } finally {
            ini_set('pcre.backtrack_limit', $previousLimit);
        }
    }

    /**
     * The documents linked to the order.
     *
     * @return list<array<mixed>>
     */
    private function documents(): array
    {
        return QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                d.id,
                d.url,
                d.mimetype,
                d.foreign_id,
                d.documentationOf,
                c.name AS category
            FROM documents AS d
            LEFT JOIN categories_to_documents AS cd ON cd.document_id = d.id
            LEFT JOIN categories AS c ON c.id = cd.category_id
            WHERE d.list_id = ? AND d.foreign_id = ?
            SQL,
            [$this->orderId, $this->patientId]
        );
    }
}
