<?php

/**
 * Which uploaded clinical documents the C-CDA import takes, and which it leaves alone.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Cda;

use OpenEMR\Services\Cda\ClinicalDocumentType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class ClinicalDocumentTypeTest extends TestCase
{
    private const SAMPLES = __DIR__ . '/../../../data/Services/Modules/CareCoordination/Model/CcdaServiceDocumentRequestor/';

    #[Test]
    #[DataProvider('documentProvider')]
    public function recognizesTheDocumentType(string $content, ?ClinicalDocumentType $expected): void
    {
        $this->assertSame($expected, ClinicalDocumentType::tryFromContent($content));
    }

    /**
     * @return array<string, array{string, ?ClinicalDocumentType}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function documentProvider(): array
    {
        $c32 = '<templateId root="2.16.840.1.113883.3.88.11.32.1"/>';
        $ccd1 = '<templateId root="2.16.840.1.113883.10.20.1"/>';
        $usRealm = '<templateId root="2.16.840.1.113883.10.20.22.1.1" extension="2015-08-01"/>';

        return [
            'C-CDA' => [self::cda($usRealm), ClinicalDocumentType::Ccda],
            'C-CDA 1.1 CCD template only' => [self::cda('<templateId root="2.16.840.1.113883.10.20.22.1.2"/>'), ClinicalDocumentType::Ccda],
            'C32' => [self::cda($c32), ClinicalDocumentType::LegacyCcd],
            'CCD 1.0' => [self::cda($ccd1), ClinicalDocumentType::LegacyCcd],
            'CCD 1.0 that is C-CDA too' => [self::cda($ccd1 . $usRealm), ClinicalDocumentType::Ccda],
            'C32 with single quotes' => [self::cda("<templateId root = '2.16.840.1.113883.3.88.11.32.1'/>"), ClinicalDocumentType::LegacyCcd],
            'C32 that is C-CDA too' => [self::cda($c32 . $usRealm), ClinicalDocumentType::Ccda],
            'C32 with a C-CDA section but no C-CDA header' => [
                self::cda($c32 . '<templateId root="2.16.840.1.113883.10.20.22.2.6.1"/>'),
                ClinicalDocumentType::LegacyCcd,
            ],
            'C32 with a C-CDA template in a comment' => [
                self::cda($c32 . '<!-- ' . $usRealm . ' -->'),
                ClinicalDocumentType::LegacyCcd,
            ],
            'C32 that holds a C-CDA document' => [
                self::cda($c32 . '<component><section>' . $usRealm . '</section></component>'),
                ClinicalDocumentType::LegacyCcd,
            ],
            'C-CDA with a C32 template in a section' => [
                self::cda('<component><section>' . $c32 . '</section></component>' . $usRealm),
                ClinicalDocumentType::Ccda,
            ],
            'CCR that quotes a CDA element' => [
                '<ContinuityOfCareRecord><!-- <ClinicalDocument> --></ContinuityOfCareRecord>',
                ClinicalDocumentType::Ccr,
            ],
            'not XML' => ['<ClinicalDocument', null],
            'C32 mentioned in the text' => [self::cda('<text>2.16.840.1.113883.3.88.11.32.1</text>'), ClinicalDocumentType::Ccda],
            'no template' => [self::cda(''), ClinicalDocumentType::Ccda],
            'CCR with a prefix' => ['<ccr:ContinuityOfCareRecord xmlns:ccr="urn:astm-org:CCR"/>', ClinicalDocumentType::Ccr],
            'CCR in the default namespace' => ['<ContinuityOfCareRecord xmlns="urn:astm-org:CCR"/>', ClinicalDocumentType::Ccr],
            'other XML' => ['<note><to>x</to></note>', null],
            'nothing' => ['', null],
        ];
    }

    #[Test]
    #[DataProvider('sampleProvider')]
    public function recognizesDocumentsTheImportReadsToday(string $file): void
    {
        $content = file_get_contents($file);
        $this->assertIsString($content);
        $this->assertSame(ClinicalDocumentType::Ccda, ClinicalDocumentType::tryFromContent($content));
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function sampleProvider(): array
    {
        return [
            'C-CDA' => [self::SAMPLES . 'ccda-example-response1.xml'],
            'QRDA Category I' => [__DIR__ . '/../../../ECQM/test_patient_qrda/2020/B_Diabetes_Adult.xml'],
        ];
    }

    #[Test]
    public function onlyCcdaIsImportable(): void
    {
        $importable = array_filter(
            ClinicalDocumentType::cases(),
            static fn(ClinicalDocumentType $type): bool => $type->isImportable()
        );
        $this->assertSame([ClinicalDocumentType::Ccda], array_values($importable));
    }

    private static function cda(string $header): string
    {
        return '<?xml version="1.0"?><ClinicalDocument xmlns="urn:hl7-org:v3">' . $header . '</ClinicalDocument>';
    }
}
