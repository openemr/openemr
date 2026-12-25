<?php

/**
 * Isolated tests for the clinical document template placeholders.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\DocumentTemplates;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\DocumentTemplates\ClinicalPlaceholder;
use OpenEMR\Services\DocumentTemplates\ClinicalPlaceholders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClinicalPlaceholdersTest extends TestCase
{
    private const VITALS = ['weight' => '154.323600', 'height' => '70.000000', 'BMI' => '22.140000'];
    private const PROVIDER = [
        'title' => 'Dr.',
        'fname' => 'Jane',
        'mname' => '',
        'lname' => 'Doe',
        'specialty' => 'Family Medicine',
    ];

    private bool $savedDisableTranslation = false;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 5) . '/library/translation.inc.php';
    }

    protected function setUp(): void
    {
        $this->savedDisableTranslation = OEGlobalsBag::getInstance()->getBoolean('disable_translation');
        OEGlobalsBag::getInstance()->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('disable_translation', $this->savedDisableTranslation);
    }

    public function testFindsPlaceholderAtOffset(): void
    {
        $text = 'Weight: {PatientWeight}, BMI: {PatientBMI}';

        $this->assertSame(ClinicalPlaceholder::PatientWeight, ClinicalPlaceholder::at($text, 8));
        $this->assertSame(ClinicalPlaceholder::PatientBMI, ClinicalPlaceholder::at($text, 30));
    }

    public function testIgnoresOtherDirectives(): void
    {
        $this->assertNull(ClinicalPlaceholder::at('{PatientName}', 0));
        $this->assertNull(ClinicalPlaceholder::at('{Patient', 0));
        $this->assertNull(ClinicalPlaceholder::at('{PatientAge}', 1));
    }

    public function testLabelsEveryPlaceholder(): void
    {
        $labels = array_map(
            static fn(ClinicalPlaceholder $placeholder): string => $placeholder->label(),
            ClinicalPlaceholder::cases(),
        );

        $this->assertSame(['Age', 'Weight', 'Height', 'BMI', 'Provider', 'Specialty'], $labels);
    }

    /**
     * @param array{weight: string, height: string} $expected
     */
    #[DataProvider('unitsProvider')]
    public function testFormatsVitalsInConfiguredUnits(bool $metric, array $expected): void
    {
        $values = ClinicalPlaceholders::fromRecords('42', self::VITALS, self::PROVIDER, $metric);

        $this->assertSame($expected['weight'], $values->value(ClinicalPlaceholder::PatientWeight));
        $this->assertSame($expected['height'], $values->value(ClinicalPlaceholder::PatientHeight));
        $this->assertSame('22.1', $values->value(ClinicalPlaceholder::PatientBMI));
    }

    /**
     * @return array<string, array{bool, array{weight: string, height: string}}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unitsProvider(): array
    {
        return [
            'US units' => [false, ['weight' => '154.3 lb', 'height' => '70 in']],
            'metric units' => [true, ['weight' => '70 kg', 'height' => '177.8 cm']],
        ];
    }

    public function testFormatsAgeAndProvider(): void
    {
        $values = ClinicalPlaceholders::fromRecords('42', self::VITALS, self::PROVIDER, false);

        $this->assertSame('42', $values->value(ClinicalPlaceholder::PatientAge));
        $this->assertSame('Dr. Jane Doe', $values->value(ClinicalPlaceholder::ProviderName));
        $this->assertSame('Family Medicine', $values->value(ClinicalPlaceholder::ProviderSpecialty));
    }

    public function testLeavesMissingValuesEmpty(): void
    {
        $values = ClinicalPlaceholders::fromRecords(
            '',
            ['weight' => '0.000000', 'height' => null, 'BMI' => 'n/a'],
            [],
            false,
        );

        foreach (ClinicalPlaceholder::cases() as $placeholder) {
            $this->assertSame('', $values->value($placeholder), $placeholder->name);
        }
    }

    public function testJoinNonEmptySkipsBlankAndNonStringColumns(): void
    {
        $row = ['fname' => ' Ann ', 'mname' => '  ', 'lname' => 'Lee', 'suffix' => 3];

        $this->assertSame('Ann Lee', ClinicalPlaceholders::joinNonEmpty($row, 'fname', 'mname', 'lname', 'suffix', 'absent'));
    }

    public function testEncodeForHtmlAttributeEncodesAttributeDelimiters(): void
    {
        $this->assertSame(
            'O&#039;Neil&#32;&quot;Pat&quot;&#9;a&#61;b&#96;[and]&#10;',
            ClinicalPlaceholders::encodeForHtmlAttribute("O'Neil \"Pat\"\ta=b`[and]\n"),
        );
    }
}
