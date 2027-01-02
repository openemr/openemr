<?php

/**
 * Renaming a document, tagging it to an encounter and filling in a missing hash save what was asked for.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Documents\Document;
use OpenEMR\Documents\DocumentController;
use PHPUnit\Framework\TestCase;

final class DocumentControllerSaveTest extends TestCase
{
    /** Arbitrary patient id the fixture document belongs to. */
    private const PATIENT_ID = 987656;
    private const CONTENT = 'document-save-test';

    private int $documentId = 0;

    private string $documentFile = '';

    private mixed $previousUserId = null;

    private mixed $previousStorageMethod = null;

    /** @var array<mixed> */
    private array $previousPost = [];

    protected function setUp(): void
    {
        // A legacy controller, which isn't autoloaded.
        require_once __DIR__ . '/../../../controllers/C_Document.class.php';

        $this->previousPost = $_POST;
        $this->previousStorageMethod = $GLOBALS['document_storage_method'] ?? null;
        $GLOBALS['document_storage_method'] = Document::STORAGE_METHOD_FILESYSTEM;
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->previousUserId = $session->get('authUserID');
        $session->set('authUserID', 1);

        // No category, so only the patient decides who can change it.
        $content = self::CONTENT;
        $document = new Document();
        $error = $document->createDocument((string) self::PATIENT_ID, 0, 'before.txt', 'text/plain', $content, '', 1, 1);
        $this->assertEmpty($error);
        $id = $document->get_id();
        $this->assertIsNumeric($id);
        $this->documentId = (int) $id;
        $url = $document->get_url();
        $this->assertIsString($url);
        $this->documentFile = substr($url, strlen('file://'));
    }

    /** Removes the document, its file and any encounter made for it. */
    protected function tearDown(): void
    {
        foreach (['forms', 'form_encounter'] as $table) {
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM $table WHERE pid = ? AND encounter IN (SELECT encounter_id FROM documents WHERE id = ? AND encounter_check = 1)",
                [self::PATIENT_ID, $this->documentId]
            );
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$this->documentId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [$this->documentId]);
        if (is_file($this->documentFile)) {
            unlink($this->documentFile);
        }
        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUserID', $this->previousUserId);
        $GLOBALS['document_storage_method'] = $this->previousStorageMethod;
        $_POST = $this->previousPost;
    }

    public function testRenames(): void
    {
        $_POST = ['process' => 'true', 'docname' => 'after.txt', 'docdate' => '2026-01-02', 'issue_id' => '0'];

        $this->controller()->update_action_process((string) self::PATIENT_ID, $this->documentId);

        $this->assertSame('after.txt', $this->saved('name'));
        $this->assertSame('2026-01-02', $this->saved('docdate'));
    }

    public function testTagsToAnExistingEncounter(): void
    {
        $_POST = ['process' => 'true', 'encounter_id' => '990655', 'encounter_check' => '', 'visit_category_id' => '0'];

        $this->controller()->tag_action_process((string) self::PATIENT_ID, $this->documentId);

        $this->assertEquals(990655, $this->saved('encounter_id'));
        $this->assertEquals(0, $this->saved('encounter_check'));
    }

    public function testTagsToTheEncounterItCreates(): void
    {
        $_POST = ['process' => 'true', 'encounter_id' => '', 'encounter_check' => 'on', 'visit_category_id' => '5'];

        $this->controller()->tag_action_process((string) self::PATIENT_ID, $this->documentId);

        $created = QueryUtils::fetchRecords(
            'SELECT encounter FROM form_encounter WHERE pid = ? AND encounter = ?',
            [self::PATIENT_ID, $this->saved('encounter_id')]
        );
        $this->assertCount(1, $created);
        $this->assertEquals(1, $this->saved('encounter_check'));
    }

    public function testFillsInAMissingHash(): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE documents SET hash = NULL WHERE id = ?', [$this->documentId]);
        $_POST = ['process' => 'true'];

        $this->controller()->validate_action_process((string) self::PATIENT_ID, $this->documentId);

        $this->assertSame(hash('sha3-512', self::CONTENT), $this->saved('hash'));
    }

    /** The controller without the page it shows after saving, or the message it sends about a tagged document. */
    private function controller(): DocumentController
    {
        return new class extends DocumentController {
            /** @param mixed $doc_id */
            public function view_action(?string $patient_id, $doc_id): string
            {
                return '';
            }

            /**
             * @param mixed $doc_id
             * @param mixed $encounter
             * @param mixed $image_procedure_id
             */
            public function image_result_indication($doc_id, $encounter, $image_procedure_id = 0): void
            {
            }
        };
    }

    private function saved(string $column): mixed
    {
        $row = QueryUtils::querySingleRow('SELECT name, docdate, encounter_id, encounter_check, hash FROM documents WHERE id = ?', [$this->documentId]);
        $this->assertIsArray($row);
        return $row[$column];
    }
}
