<?php

/**
 * What the eye exam says about a visit's fax, and the PDF it attaches.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Forms\EyeMag;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Forms\EyeMag\VisitFax;
use OpenEMR\Services\Email\MyMailer;
use PHPUnit\Framework\TestCase;

final class VisitFaxTest extends TestCase
{
    /** Well above what the test database hands out. */
    private const PID = 990000004;
    private const DOCUMENT = 990000005;

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM form_taskman WHERE PATIENT_ID = ?', [self::PID]);
        QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [self::DOCUMENT]);
    }

    public function testAFaxMarkedNotSentSaysSo(): void
    {
        $sql = <<<'SQL'
        INSERT INTO form_taskman (
            REQ_DATE, FROM_ID, TO_ID, PATIENT_ID, DOC_TYPE, METHOD, COMPLETED_DATE
        )
        VALUES (NOW(), 1, 1, ?, 'Fax', '', '2026-12-30 10:11:12')
        SQL;
        $id = QueryUtils::sqlInsert($sql, [self::PID]);
        $sent = $this->task($id);
        $this->assertFalse(VisitFax::wasNotSent($sent));
        $this->assertStringEndsWith(' 2026-12-30 10:11:12', VisitFax::linkTitle($sent));

        VisitFax::markNotSent($sent);

        $notSent = $this->task($id);
        $this->assertTrue(VisitFax::wasNotSent($notSent));
        $this->assertStringContainsString('not faxed', VisitFax::linkTitle($notSent));
    }

    public function testThePdfIsAttached(): void
    {
        $mail = new MyMailer();

        $this->assertTrue(VisitFax::attachPdf($mail, '%PDF-1.7 report', 'Fax_1_Smith.pdf'));
        $this->assertTrue($mail->attachmentExists());
    }

    public function testNothingToAttachIsAFailure(): void
    {
        $mail = new MyMailer();

        $this->assertFalse(VisitFax::attachPdf($mail, '', 'Fax_1_Smith.pdf'));
        $this->assertFalse(VisitFax::attachPdf($mail, false, 'Fax_1_Smith.pdf'));
        $this->assertFalse(VisitFax::attachDocument($mail, ['DOC_ID' => null]));
        $this->assertFalse($mail->attachmentExists());
    }

    public function testAMissingStoredFileIsAFailure(): void
    {
        $sql = <<<'SQL'
        INSERT INTO documents (id, foreign_id, url, mimetype, storagemethod, path_depth)
        VALUES (?, ?, 'file:///nowhere/990000004/missing', 'application/pdf', 0, 1)
        SQL;
        QueryUtils::sqlStatementThrowException($sql, [self::DOCUMENT, self::PID]);
        $mail = new MyMailer();

        $this->assertFalse(VisitFax::attachDocument($mail, ['DOC_ID' => self::DOCUMENT]));
        $this->assertFalse($mail->attachmentExists());
    }

    public function testTheMessageSaysWhetherThePdfWasSaved(): void
    {
        $this->assertStringContainsString('was saved', VisitFax::notSentMessage(['DOC_ID' => '12']));
        $this->assertStringContainsString('could not be saved', VisitFax::notSentMessage(['DOC_ID' => '']));
        $this->assertStringContainsString('could not be saved', VisitFax::notSentMessage(['DOC_ID' => 0]));
    }

    /**
     * @return array<mixed>
     */
    private function task(int $id): array
    {
        $row = QueryUtils::querySingleRow('SELECT * FROM form_taskman WHERE ID = ?', [$id]);
        $this->assertIsArray($row);

        return $row;
    }
}
