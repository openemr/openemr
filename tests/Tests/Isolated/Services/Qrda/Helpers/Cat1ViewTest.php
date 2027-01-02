<?php

/**
 * A QRDA I export writes every code of an entry, and no code can break its XML.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Qrda\Helpers;

use Mustache_Context;
use OpenEMR\Cqm\Qdm\BaseTypes\Code;
use OpenEMR\Cqm\Qdm\BaseTypes\Interval;
use OpenEMR\Cqm\Qdm\Diagnosis;
use OpenEMR\Cqm\Qdm\Patient;
use OpenEMR\Services\Qrda\Cat1;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Cat1ViewTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function codes(): array
    {
        return [
            'a plain code' => ['170378007'],
            'a quote' => ['1"2'],
            'markup' => ['1"/><b a="'],
            'an ampersand' => ['1&2'],
        ];
    }

    #[DataProvider('codes')]
    public function testACodeKeepsTheXmlWellFormed(string $code): void
    {
        $attributes = (new Cat1(new Patient()))->code_and_codesystem(new Mustache_Context(['code' => $code, 'system' => '2.16.840.1.113883.6.96']));

        $xml = new \SimpleXMLElement('<value ' . $attributes . '/>');
        $this->assertSame($code, (string) $xml['code']);
        $this->assertSame('2.16.840.1.113883.6.96', (string) $xml['codeSystem']);
    }

    /**
     * @return array<string, array{list<array{string, string}>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function codeLists(): array
    {
        $icd10 = ['E11.9', '2.16.840.1.113883.6.90'];
        $snomed = ['44054006', '2.16.840.1.113883.6.96'];
        return [
            'one code' => [[$icd10]],
            'two codes' => [[$icd10, $snomed]],
            'three codes' => [[$icd10, $snomed, ['250.00', '2.16.840.1.113883.6.103']]],
            'markup in each of two codes' => [[['1"/><b a="', $icd10[1]], ['1&2', $snomed[1]]]],
        ];
    }

    /**
     * @param list<array{string, string}> $codes
     */
    #[DataProvider('codeLists')]
    public function testADiagnosisIsExportedWithAllItsCodes(array $codes): void
    {
        $diagnosis = new Diagnosis(['prevalencePeriod' => new Interval(['low' => '2025-01-01 00:00:00', 'high' => null, 'lowClosed' => true, 'highClosed' => true])]);
        foreach ($codes as [$code, $system]) {
            $diagnosis->addCode(new Code(['code' => $code, 'system' => $system]));
        }
        $patient = new Patient();
        $patient->dataElements = [$diagnosis];

        $document = new \SimpleXMLElement((new Cat1($patient))->renderCat1Xml());
        $document->registerXPathNamespace('v3', 'urn:hl7-org:v3');
        $observation = '//v3:observation[v3:templateId/@root="2.16.840.1.113883.10.20.24.3.135"]';

        $exported = [];
        // The primary code comes first, then each other code as its translation.
        foreach ($document->xpath("$observation/v3:value | $observation/v3:value/v3:translation") ?: [] as $element) {
            $exported[] = [(string) $element['code'], (string) $element['codeSystem']];
        }
        $this->assertSame($codes, $exported);
    }

    public function testStringResultIsXmlEscaped(): void
    {
        $result = (new Cat1(new Patient()))->result_value(new Mustache_Context(['result' => '<4']));
        $this->assertIsString($result);
        $document = new \SimpleXMLElement(
            '<root xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">' . $result . '</root>'
        );

        $this->assertSame('<4', (string) $document->value);
    }

    public function testStringValueAttributeIsXmlEscaped(): void
    {
        $result = (new Cat1(new Patient()))->result_value(
            new Mustache_Context(['result' => ['value' => '<5 & >2']])
        );
        $this->assertIsString($result);
        $document = new \SimpleXMLElement(
            '<root xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">' . $result . '</root>'
        );

        $this->assertSame('<5 & >2', (string) $document->value['value']);
    }
}
