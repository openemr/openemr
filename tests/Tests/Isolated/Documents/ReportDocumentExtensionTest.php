<?php

/**
 * Pins how the patient report decides what kind of file a document is
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Documents;

use OpenEMR\Common\Utils\LenientBase64;
use OpenEMR\Documents\ReportDocumentExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReportDocumentExtensionTest extends TestCase
{
    private const PDF = <<<'PDF_WRAP'
    %PDF-1.7
    1 0 obj
    <<>>
    endobj
    PDF_WRAP;
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /**
     * @return array<string, array{string, ?string, ?string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function documentProvider(): array
    {
        $png = LenientBase64::decode(self::PNG_BASE64);

        return [
            'PDF named without an extension' => ['records from another clinic', 'application/pdf', self::PDF, '.pdf'],
            'PDF whose name ends in a date' => ['24', 'application/pdf', self::PDF, '.pdf'],
            'PDF named .html' => ['.html', 'application/pdf', self::PDF, '.pdf'],
            'PDF stored under the wrong type' => ['scan', 'application/octet-stream', self::PDF, '.pdf'],
            'image named without an extension' => ['photo', 'image/png', $png, '.png'],
            'content outranks a stored PDF type' => ['photo', 'application/pdf', $png, '.png'],
            'unknown content keeps the name' => ['.docx', 'application/octet-stream', 'plain words', '.docx'],
            'unread PDF goes by its stored type' => ['records', 'application/pdf', null, '.pdf'],
            'empty content goes by the stored type' => ['records', 'application/pdf', '', '.pdf'],
            'unread image keeps the name' => ['.jpg', 'image/jpeg', null, '.jpg'],
            'nothing known keeps the name' => ['records', null, null, 'records'],
        ];
    }

    #[DataProvider('documentProvider')]
    public function testResolve(string $nameExtension, ?string $storedType, ?string $content, string $expected): void
    {
        $this->assertSame($expected, ReportDocumentExtension::resolve($nameExtension, $storedType, $content));
    }
}
