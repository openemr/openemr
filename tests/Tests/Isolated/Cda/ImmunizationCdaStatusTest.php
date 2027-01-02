<?php

/**
 * Tests the immunization status sent to the C-CDA immunization renderer.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yezheng Li <16505983+yezhengli-Mr9@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Yezheng Li <16505983+yezhengli-Mr9@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Cda;

use DOMDocument;
use DOMElement;
use DOMXPath;
use OpenEMR\Cda\ImmunizationCdaStatus;
use OpenEMR\Cda\InternalToCdaConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImmunizationCdaStatusTest extends TestCase
{
    /**
     * @return array<string, array{?string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function completionStatusProvider(): array
    {
        return [
            'completed' => ['Completed', 'completed'],
            'refused' => ['Refused', 'refused'],
            'not administered' => ['Not_Administered', 'refused'],
            'partially administered' => ['Partially_Administered', 'completed'],
            'negated C-CDA import' => ['negated', 'refused'],
            'completed C-CDA import' => ['completed', 'completed'],
            'not set' => [null, 'completed'],
            'empty' => ['', 'completed'],
        ];
    }

    #[DataProvider('completionStatusProvider')]
    public function testCompletionStatusMapsToCdaStatus(?string $completionStatus, string $expected): void
    {
        self::assertSame($expected, ImmunizationCdaStatus::fromCompletionStatus($completionStatus));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function negationProvider(): array
    {
        return [
            'completed dose is administered' => ['Completed', 'false'],
            'refused dose is not given' => ['Refused', 'true'],
            'not administered dose is not given' => ['Not_Administered', 'true'],
        ];
    }

    #[DataProvider('negationProvider')]
    public function testImmunizationEntryNegationFollowsCompletionStatus(string $completionStatus, string $negationInd): void
    {
        $status = ImmunizationCdaStatus::fromCompletionStatus($completionStatus);
        $input = <<<XML
            <CCDA>
                <patient>
                    <fname>Happy</fname>
                    <lname>Kid</lname>
                </patient>
                <immunizations>
                    <immunization>
                        <extension>IMM-1</extension>
                        <cvx_code>140</cvx_code>
                        <code_text>Influenza</code_text>
                        <administered_on>2015-07-22</administered_on>
                        <administered_formatted>20150722</administered_formatted>
                        <status>{$status}</status>
                    </immunization>
                </immunizations>
            </CCDA>
            XML;

        $dom = new DOMDocument();
        self::assertTrue($dom->loadXML((new InternalToCdaConverter())->convert($input)), 'Converter output must be XML');
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('hl7', 'urn:hl7-org:v3');

        $entries = $xpath->query("//hl7:substanceAdministration[hl7:templateId[@root='2.16.840.1.113883.10.20.22.4.52']]");
        self::assertNotFalse($entries, 'Immunization activity query must be valid');
        self::assertSame(1, $entries->length, 'One Immunization Activity is emitted');
        $entry = $entries->item(0);
        self::assertInstanceOf(DOMElement::class, $entry);
        self::assertSame($negationInd, $entry->getAttribute('negationInd'));
        self::assertSame('EVN', $entry->getAttribute('moodCode'));
    }
}
