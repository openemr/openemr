<?php

/**
 * Database tests for the DICOM viewer settings kept with a document.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Documents;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Documents\DicomViewerSettings;
use OpenEMR\Services\Cda\CdaValidateDocuments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DicomViewerSettingsTest extends TestCase
{
    private const DOCUMENT_ID = 990716970;

    protected function setUp(): void
    {
        $sql = <<<'SQL'
            INSERT INTO documents (id, mimetype, foreign_id, revision, imported)
            VALUES (?, 'application/dicom', 0, NOW(), 0)
            SQL;
        QueryUtils::sqlStatementThrowException($sql, [self::DOCUMENT_ID]);
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [self::DOCUMENT_ID]);
    }

    public function testSettingsReplaceSettings(): void
    {
        $this->assertSame('', DicomViewerSettings::fetch(self::DOCUMENT_ID), 'before any are saved');

        foreach (['{"window":1}', '{"window":2}', '{"window":2}', ''] as $settings) {
            $this->assertTrue(DicomViewerSettings::save(self::DOCUMENT_ID, $settings), $settings);
            $this->assertSame($settings, DicomViewerSettings::fetch(self::DOCUMENT_ID));
        }
    }

    public function testADocumentThatDoesNotExistSavesNothing(): void
    {
        $this->assertFalse(DicomViewerSettings::save(self::DOCUMENT_ID + 1, 'Settings'));
    }

    /**
     * @return array<string, array{?array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function reports(): array
    {
        return [
            'a report' => [['errorCount' => 1, 'errors' => ['Missing telecom']]],
            'an empty report' => [null],
        ];
    }

    /**
     * An import saves the report first and marks the document as imported later. The document here is
     * between the two, as it is for a settings request that arrives during the import.
     *
     * @param ?array<string, mixed> $report
     */
    #[DataProvider('reports')]
    public function testAValidationReportIsNeitherReplacedNorReadAsSettings(?array $report): void
    {
        (new CdaValidateDocuments())->saveValidationLog(self::DOCUMENT_ID, $report);
        $before = $this->documentData();
        $this->assertSame(json_encode($report ?? []), $before);

        $this->assertFalse(DicomViewerSettings::save(self::DOCUMENT_ID, 'Settings'));
        $this->assertSame($before, $this->documentData());
        $this->assertSame('', DicomViewerSettings::fetch(self::DOCUMENT_ID));
    }

    public function testAnImportReplacesSettings(): void
    {
        DicomViewerSettings::save(self::DOCUMENT_ID, 'Settings');

        (new CdaValidateDocuments())->saveValidationLog(self::DOCUMENT_ID, ['errorCount' => 0]);

        $this->assertSame('{"errorCount":0}', $this->documentData());
    }

    private function documentData(): mixed
    {
        return QueryUtils::fetchSingleValue(
            'SELECT document_data FROM documents WHERE id = ?',
            'document_data',
            [self::DOCUMENT_ID],
        );
    }
}
