<?php

/**
 * An eye exam's saved report and its faxes are separate tasks.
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
use OpenEMR\Forms\EyeMag\VisitDocumentTask;
use PHPUnit\Framework\TestCase;

final class VisitDocumentTaskTest extends TestCase
{
    /** Ids well above what the test database hands out. */
    private const PID = 990000001;
    private const ENCOUNTER = 990000002;
    /** The visit's provider, who is also the patient's referring doctor. */
    private const PROVIDER = 990000003;

    protected function setUp(): void
    {
        $this->clear();
    }

    protected function tearDown(): void
    {
        $this->clear();
    }

    public function testASavedReportDoesNotCountAsAFax(): void
    {
        $this->addTask('Report');

        $this->assertNull($this->find('Fax'));
        $this->assertNull($this->find('Fax-resend'));
        $this->assertNull(VisitDocumentTask::findFax(self::PROVIDER, self::PID, self::ENCOUNTER));
        $this->assertSame('Report', $this->find('Report')['DOC_TYPE'] ?? null);
    }

    public function testAFaxDoesNotCountAsASavedReport(): void
    {
        $this->addTask('Fax');

        $this->assertNull($this->find('Report'));
        $this->assertSame('Fax', $this->find('Fax')['DOC_TYPE'] ?? null);
        $fax = VisitDocumentTask::findFax(self::PROVIDER, self::PID, self::ENCOUNTER);
        $this->assertSame('Fax', $fax['DOC_TYPE'] ?? null);
    }

    public function testAResendFindsTheFirstFax(): void
    {
        $this->addTask('Fax');

        $this->assertSame('Fax', $this->find('Fax-resend')['DOC_TYPE'] ?? null);
    }

    public function testFindFaxReturnsTheLatest(): void
    {
        $this->addTask('Fax');
        $first = VisitDocumentTask::findFax(self::PROVIDER, self::PID, self::ENCOUNTER);
        $this->addTask('Fax');
        $latest = VisitDocumentTask::findFax(self::PROVIDER, self::PID, self::ENCOUNTER);

        $this->assertNotNull($first);
        $this->assertNotNull($latest);
        $this->assertGreaterThan($first['ID'], $latest['ID']);
    }

    public function testDeletingOneKindKeepsTheOther(): void
    {
        $this->addTask('Report');
        $this->addTask('Fax');

        VisitDocumentTask::delete(self::PROVIDER, self::PROVIDER, self::PID, self::ENCOUNTER, 'Fax-resend');

        $this->assertNull($this->find('Fax'));
        $this->assertNotNull($this->find('Report'));

        $this->addTask('Fax');
        VisitDocumentTask::delete(self::PROVIDER, self::PROVIDER, self::PID, self::ENCOUNTER, 'Report');

        $this->assertNull($this->find('Report'));
        $this->assertNotNull($this->find('Fax'));
    }

    /**
     * @return ?array<mixed>
     */
    private function find(string $docType): ?array
    {
        return VisitDocumentTask::find(self::PROVIDER, self::PROVIDER, self::PID, self::ENCOUNTER, $docType);
    }

    private function addTask(string $docType): void
    {
        $sql = <<<'SQL'
        INSERT INTO form_taskman (
            REQ_DATE, FROM_ID, TO_ID, PATIENT_ID, DOC_TYPE, ENC_ID, METHOD
        )
        VALUES (NOW(), ?, ?, ?, ?, ?, '')
        SQL;
        QueryUtils::sqlStatementThrowException(
            $sql,
            [self::PROVIDER, self::PROVIDER, self::PID, $docType, self::ENCOUNTER],
        );
    }

    private function clear(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM form_taskman WHERE PATIENT_ID = ?', [self::PID]);
    }
}
