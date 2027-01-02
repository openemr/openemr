<?php

/**
 * A staged C-CDA is charted only for the patient who has the document, or for any patient if nobody has it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\CareCoordination\Controller;

use Carecoordination\Controller\CarecoordinationController;
use Carecoordination\Model\CarecoordinationTable;
use Documents\Controller\DocumentsController;
use Documents\Model\DocumentsTable;
use Laminas\Http\Request;
use Laminas\Http\Response;
use Laminas\Mvc\MvcEvent;
use Laminas\Router\Http\Segment;
use Laminas\Router\Http\TreeRouteStack;
use Laminas\Stdlib\Parameters;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Documents\Document;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CarecoordinationApprovalTest extends TestCase
{
    private const CCDA = __DIR__ . '/../../../../data/Services/Modules/CareCoordination/Model/CcdaServiceDocumentRequestor/ccda-example-response1.xml';
    private const SESSION_VALUES = ['authUser' => 'admin', 'authUserID' => 1, 'authProvider' => 'Default'];

    private int $documentId = 0;

    private int $amid = 0;

    private int $pid = 0;

    private int $otherPid = 0;

    /** @var array<string, mixed> */
    private array $savedSession = [];

    /** Stages a C-CDA that no patient has, and adds two patients. */
    protected function setUp(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach ([...array_keys(self::SESSION_VALUES), 'csrf_private_key'] as $key) {
            if ($session->has($key)) {
                $this->savedSession[$key] = $session->get($key);
            }
        }
        foreach (self::SESSION_VALUES as $key => $value) {
            $session->set($key, $value);
        }
        CsrfUtils::setupCsrfKey($session);

        $this->pid = $this->addPatient();
        $this->otherPid = $this->addPatient();

        $content = file_get_contents(self::CCDA);
        $this->assertIsString($content);
        $categoryId = QueryUtils::fetchSingleValue("SELECT id FROM categories WHERE name = 'CCDA'", 'id');
        $this->assertIsNumeric($categoryId);
        $document = new Document();
        $this->assertSame('', $document->createDocument('0', (int) $categoryId, 'fixture-approval.xml', 'text/xml', $content));
        $id = $document->get_id();
        $this->assertIsNumeric($id);
        $this->documentId = (int) $id;
        $this->assertTrue((new CarecoordinationTable())->import($this->documentId));
        $amid = $this->documentRow()['audit_master_id'];
        $this->assertIsNumeric($amid);
        $this->amid = (int) $amid;
    }

    /** Removes the document, its file, what was staged from it and the patients. */
    protected function tearDown(): void
    {
        CurrentRequest::reset();
        $path = substr((new Document($this->documentId))->get_url() ?? '', strlen('file://'));
        QueryUtils::sqlStatementThrowException('DELETE FROM audit_details WHERE audit_master_id = ?', [$this->amid]);
        QueryUtils::sqlStatementThrowException('DELETE FROM audit_master WHERE id = ?', [$this->amid]);
        QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$this->documentId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [$this->documentId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM amc_misc_data WHERE pid IN (?, ?)', [$this->pid, $this->otherPid]);
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid IN (?, ?)', [$this->pid, $this->otherPid]);
        if (is_file($path)) {
            unlink($path);
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach ([...array_keys(self::SESSION_VALUES), 'csrf_private_key'] as $key) {
            $session->remove($key);
        }
        foreach ($this->savedSession as $key => $value) {
            $session->set($key, $value);
        }
    }

    #[Test]
    public function chartsADocumentThatNobodyHas(): void
    {
        $this->assertStringEndsWith('/carecoordination/upload', $this->approveFor($this->pid));

        $this->assertDocument(pid: $this->pid, status: 2);
        $this->assertSame('Approved City', $this->city($this->pid));
    }

    #[Test]
    public function chartsADocumentForThePatientWhoHasIt(): void
    {
        (new Document($this->documentId))->change_patient($this->pid);

        $this->assertStringEndsWith('/carecoordination/upload', $this->approveFor($this->pid));

        $this->assertDocument(pid: $this->pid, status: 2);
        $this->assertSame('Approved City', $this->city($this->pid));
    }

    #[Test]
    public function doesNotChartADocumentThatAnotherPatientHas(): void
    {
        (new Document($this->documentId))->change_patient($this->otherPid);

        $location = $this->approveFor($this->pid);

        $this->assertDocument(pid: $this->otherPid, status: 1);
        $this->assertSame('', $this->city($this->pid));
        $this->assertStringEndsWith('/carecoordination/upload?has_other_patient=1', $location);
    }

    /** Otherwise the document would belong to a patient whose chart got nothing, and couldn't go to another. */
    #[Test]
    public function changesNothingWhenChartingFails(): void
    {
        $table = new class extends CarecoordinationTable {
            /** @param mixed $lab_array */
            public function buildLabArray($lab_array): never
            {
                throw new \RuntimeException('charting failed');
            }
        };

        try {
            $this->approveFor($this->pid, $table);
            $this->fail('The failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('charting failed', $e->getMessage());
        }

        $this->assertDocument(pid: 0, status: 1);
        $this->assertSame('', $this->city($this->pid));
    }

    #[Test]
    public function doesNotCreateAPatientFromADocumentThatHasOne(): void
    {
        (new Document($this->documentId))->change_patient($this->otherPid);
        $before = $this->countPatients();

        $this->assertFalse((new CarecoordinationTable())->insert_patient($this->amid, $this->documentId));

        $this->assertDocument(pid: $this->otherPid, status: 1);
        $this->assertSame($before, $this->countPatients());
    }

    #[Test]
    public function listsWhoHasTheDocument(): void
    {
        (new Document($this->documentId))->change_patient($this->otherPid);

        $rows = array_column((new CarecoordinationTable())->document_fetch(['cat_title' => 'CCDA', 'type' => '12']), 'document_pid', 'document_id');

        $this->assertEquals($this->otherPid, $rows[$this->documentId] ?? null);
    }

    /** Approves the review for a patient, as the review page does, and returns where it sends the browser. */
    private function approveFor(int $pid, CarecoordinationTable $table = new CarecoordinationTable()): string
    {
        $post = [
            'setval' => 'approve',
            'amid' => (string) $this->amid,
            'pid' => (string) $pid,
            'patient_data-city' => 'Approved City',
            'patient_data-city-sel' => 'update',
            'csrf_token_form' => CsrfUtils::collectCsrfToken(SessionWrapperFactory::getInstance()->getActiveSession()),
        ];
        CurrentRequest::set(new HttpRestRequest([], $post, [], [], [], ['REQUEST_METHOD' => 'POST']));
        $controller = new CarecoordinationController($table, new DocumentsController(new DocumentsTable()));
        $request = $controller->getRequest();
        $request->setMethod(Request::METHOD_POST);
        $request->setPost(new Parameters($post));
        $router = new TreeRouteStack();
        $router->addRoute('carecoordination', ['type' => Segment::class, 'options' => ['route' => '/carecoordination[/:action]']]);
        $event = new MvcEvent();
        $event->setRouter($router);
        $event->setResponse(new Response());
        $controller->setEvent($event);

        $response = $controller->revandapproveAction();

        $this->assertInstanceOf(Response::class, $response);
        $location = $response->getHeaders()->get('Location');
        $this->assertInstanceOf(\Laminas\Http\Header\Location::class, $location);
        return $location->getUri();
    }

    private function assertDocument(int $pid, int $status): void
    {
        $row = $this->documentRow();
        $this->assertEquals($pid, $row['foreign_id']);
        $this->assertEquals($status, $row['audit_master_approval_status']);
        $this->assertEquals($status, QueryUtils::fetchSingleValue('SELECT approval_status FROM audit_master WHERE id = ?', 'approval_status', [$this->amid]));
    }

    /** @return array<mixed> */
    private function documentRow(): array
    {
        $row = QueryUtils::querySingleRow('SELECT foreign_id, audit_master_id, audit_master_approval_status FROM documents WHERE id = ?', [$this->documentId]);
        $this->assertIsArray($row);
        return $row;
    }

    private function addPatient(): int
    {
        $pid = QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(pid), 0) + 1 AS next_pid FROM patient_data', 'next_pid');
        $this->assertIsNumeric($pid);
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO patient_data (pid, uuid, fname, lname, city, `date`) VALUES (?, ?, 'test-fixture-approval', 'test-fixture-approval', '', NOW())",
            [$pid, random_bytes(16)]
        );
        return (int) $pid;
    }

    private function city(int $pid): mixed
    {
        return QueryUtils::fetchSingleValue('SELECT city FROM patient_data WHERE pid = ?', 'city', [$pid]);
    }

    private function countPatients(): mixed
    {
        return QueryUtils::fetchSingleValue('SELECT COUNT(*) AS total FROM patient_data', 'total');
    }
}
