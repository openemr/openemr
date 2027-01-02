<?php

/**
 * The Eye Exam report says when it cannot load the patient photo, and leaves the error itself to the log.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Forms\EyeMag;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Document;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function Symfony\Component\String\u;

final class ReportPatientPhotoTest extends TestCase
{
    /** Ids well above what the test database hands out. */
    private const PID = 990000201;
    private const ENCOUNTER = 990000202;
    private const FORM_ID = 990000203;

    private const EXAM_TABLES = [
        'form_eye_base', 'form_eye_hpi', 'form_eye_ros', 'form_eye_vitals', 'form_eye_acuity', 'form_eye_refraction',
        'form_eye_biometrics', 'form_eye_external', 'form_eye_antseg', 'form_eye_postseg', 'form_eye_neuro', 'form_eye_locking',
    ];

    private int $documentId = 0;

    private string $photoFile = '';

    /** @var array<string, mixed> */
    private array $savedSession = [];

    /** @var array<string, mixed> */
    private array $savedGlobals = [];

    protected function setUp(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach (['authUser' => 'admin', 'authUserID' => 1] as $key => $value) {
            $this->savedSession[$key] = $session->get($key);
            $session->set($key, $value);
        }
        $globals = OEGlobalsBag::getInstance();
        foreach (
            [
            'pid' => self::PID,
            'document_storage_method' => Document::STORAGE_METHOD_FILESYSTEM,
            'PDF_OUTPUT' => 0,
            ] as $key => $value
        ) {
            $this->savedGlobals[$key] = $globals->get($key);
            $globals->set($key, $value);
        }
        $this->deleteExam();
        $this->addExam();
        $this->addPhoto();
    }

    protected function tearDown(): void
    {
        $this->deleteExam();
        QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$this->documentId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [$this->documentId]);
        (new Filesystem())->remove($this->photoFile);
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach ($this->savedSession as $key => $value) {
            $session->set($key, $value);
        }
        $globals = OEGlobalsBag::getInstance();
        foreach ($this->savedGlobals as $key => $value) {
            $globals->set($key, $value);
        }
    }

    public function testKeepsTheErrorOutOfTheReport(): void
    {
        // Has an encryption version prefix but cannot be decrypted.
        (new Filesystem())->dumpFile($this->photoFile, '007 damaged');

        $report = $this->report();

        $this->assertStringContainsString('The patient photo could not be loaded.', $report);
        $this->assertStringNotContainsString('CryptoGenException', $report);
        $this->assertStringNotContainsString('Stack trace', $report);
    }

    public function testShowsThePhoto(): void
    {
        $report = $this->report();

        $this->assertStringContainsString('context=patient_picture', $report);
        $this->assertStringNotContainsString('The patient photo could not be loaded.', $report);
    }

    public function testPutsThePhotoInThePdf(): void
    {
        OEGlobalsBag::getInstance()->set('PDF_OUTPUT', 1);

        $photo = u($this->report())->match("/<img src='([^']+)' style='width:220px;'>/")[1] ?? null;

        $this->assertIsString($photo);
        $filesystem = new Filesystem();
        $this->assertSame('photo', $filesystem->readFile($photo));
        $filesystem->remove($photo);
    }

    private function report(): string
    {
        require_once __DIR__ . '/../../../../../interface/forms/eye_mag/report.php';
        ob_start();
        try {
            narrative((string) self::PID, (string) self::ENCOUNTER, '1', (string) self::FORM_ID, 'TEXT');
        } finally {
            $report = (string) ob_get_clean();
        }
        return $report;
    }

    private function addExam(): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO form_encounter (date, pid, encounter) VALUES (NOW(), ?, ?)',
            [self::PID, self::ENCOUNTER]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO forms (date, encounter, form_name, form_id, pid, formdir, deleted) VALUES (NOW(), ?, 'Eye Exam', ?, ?, 'eye_mag', 0)",
            [self::ENCOUNTER, self::FORM_ID, self::PID]
        );
        foreach (self::EXAM_TABLES as $table) {
            QueryUtils::sqlStatementThrowException("INSERT INTO $table (id, pid) VALUES (?, ?)", [self::FORM_ID, self::PID]);
        }
    }

    private function deleteExam(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE pid = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM forms WHERE pid = ?', [self::PID]);
        foreach (self::EXAM_TABLES as $table) {
            QueryUtils::sqlStatementThrowException("DELETE FROM $table WHERE id = ?", [self::FORM_ID]);
        }
    }

    private function addPhoto(): void
    {
        $category = QueryUtils::fetchSingleValue(
            'SELECT id FROM categories WHERE name = ?',
            'id',
            [OEGlobalsBag::getInstance()->getString('patient_photo_category_name')]
        );
        $this->assertIsNumeric($category);
        $content = 'photo';
        $document = new Document();
        $error = $document->createDocument((string) self::PID, (int) $category, 'photo.jpg', 'image/jpeg', $content, '', 1, 1);
        $this->assertEmpty($error);
        $id = $document->get_id();
        $this->assertIsNumeric($id);
        $this->documentId = (int) $id;
        QueryUtils::sqlStatementThrowException('UPDATE documents SET encrypted = 1 WHERE id = ?', [$this->documentId]);
        $url = $document->get_url();
        $this->assertIsString($url);
        $this->photoFile = substr($url, strlen('file://'));
    }
}
