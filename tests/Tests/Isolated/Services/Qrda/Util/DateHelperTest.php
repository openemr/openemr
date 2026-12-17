<?php

/**
 * Isolated DateHelper Test
 *
 * Tests QRDA DateHelper formatting utilities.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Tests\Isolated\Services\Qrda\Util;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Mustache_Context;
use OpenEMR\Cqm\Qdm\AdverseEvent;
use OpenEMR\Cqm\Qdm\BaseTypes\DateTime;
use OpenEMR\Cqm\Qdm\ImmunizationAdministered;
use OpenEMR\Cqm\Qdm\Patient;
use OpenEMR\Services\Qrda\Cat1;
use OpenEMR\Services\Qrda\Util\DateHelper;
use PHPUnit\Framework\TestCase;

final class DateHelperTest extends TestCase
{
    public function testFormatDatetimeCqmWithValidDatetime(): void
    {
        $result = DateHelper::format_datetime_cqm('2024-06-15 14:30:00');
        $this->assertSame('2024-06-15T14:30:00.000+00:00', $result);
    }

    public function testFormatDatetimeCqmWithDateOnly(): void
    {
        $result = DateHelper::format_datetime_cqm('2024-06-15');
        $this->assertSame('2024-06-15T00:00:00.000+00:00', $result);
    }

    public function testFormatDatetimeCqmWithMidnight(): void
    {
        $result = DateHelper::format_datetime_cqm('2024-01-01 00:00:00');
        $this->assertSame('2024-01-01T00:00:00.000+00:00', $result);
    }

    public function testFormatDatetimeCqmWithEndOfDay(): void
    {
        $result = DateHelper::format_datetime_cqm('2024-12-31 23:59:59');
        $this->assertSame('2024-12-31T23:59:59.000+00:00', $result);
    }

    public function testFormatDatetimeWithValidDatetime(): void
    {
        $result = DateHelper::format_datetime('2024-06-15 14:30:45');
        $this->assertSame('20240615143045', $result);
    }

    public function testFormatDatetimeWithDateOnly(): void
    {
        $result = DateHelper::format_datetime('2024-06-15');
        $this->assertSame('20240615000000', $result);
    }

    public function testFormatDateWithValidDate(): void
    {
        $result = DateHelper::format_date('2024-06-15');
        $this->assertSame('20240615', $result);
    }

    public function testFormatDateWithDatetime(): void
    {
        // Time component should be ignored
        $result = DateHelper::format_date('2024-06-15 14:30:00');
        $this->assertSame('20240615', $result);
    }

    public function testFormatDateWithDifferentInputFormats(): void
    {
        // strtotime handles various formats
        $this->assertSame('20240615', DateHelper::format_date('June 15, 2024'));
        $this->assertSame('20240615', DateHelper::format_date('15-Jun-2024'));
    }

    public function testFormatDatetimeCqmOutputFormat(): void
    {
        // Verify ISO 8601 format with milliseconds and timezone
        $result = DateHelper::format_datetime_cqm('2024-03-10 08:15:30');
        $this->assertIsString($result);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.000\+00:00$/',
            $result
        );
    }

    public function testFormatDatetimeOutputFormat(): void
    {
        // Verify QRDA XML format (YYYYMMDDHHmmss)
        $result = DateHelper::format_datetime('2024-03-10 08:15:30');
        $this->assertIsString($result);
        $this->assertMatchesRegularExpression('/^\d{14}$/', $result);
    }

    public function testFormatDateOutputFormat(): void
    {
        // Verify YYYYMMDD format
        $result = DateHelper::format_date('2024-03-10');
        $this->assertMatchesRegularExpression('/^\d{8}$/', $result);
    }

    public function testLeapYearDate(): void
    {
        $result = DateHelper::format_date('2024-02-29');
        $this->assertSame('20240229', $result);
    }

    public function testYearBoundaries(): void
    {
        $this->assertSame('20231231', DateHelper::format_date('2023-12-31'));
        $this->assertSame('20240101', DateHelper::format_date('2024-01-01'));
    }

    public function testFormatDatetimeCqmPreservesTime(): void
    {
        // Test that seconds are preserved
        $result = DateHelper::format_datetime_cqm('2024-06-15 12:34:56');
        $this->assertIsString($result);
        $this->assertStringContainsString('12:34:56', $result);
    }

    public function testFormatDatetimeCqmWithVariousTimezoneFormats(): void
    {
        // Different input formats should produce consistent output
        $result1 = DateHelper::format_datetime_cqm('2024-06-15 14:30:00');
        $result2 = DateHelper::format_datetime_cqm('2024-06-15T14:30:00');
        $this->assertSame($result1, $result2);
    }

    public function testFormatDatetimeWithSingleDigitValues(): void
    {
        // Ensure zero-padding works correctly
        $result = DateHelper::format_datetime('2024-01-05 03:07:09');
        $this->assertSame('20240105030709', $result);
    }

    public function testFormatDateMonthBoundaries(): void
    {
        // Test first and last days of various months
        $this->assertSame('20240131', DateHelper::format_date('2024-01-31'));
        $this->assertSame('20240430', DateHelper::format_date('2024-04-30'));
        $this->assertSame('20241031', DateHelper::format_date('2024-10-31'));
    }

    public function testInvalidDatesDoNotBecomeEpoch(): void
    {
        foreach ([null, '', '   ', 'not-a-date', '0000-00-00', '0000-00-00 00:00:00'] as $invalidDate) {
            $this->assertNull(DateHelper::format_datetime_cqm($invalidDate));
            $this->assertNull(DateHelper::format_datetime($invalidDate));
            $this->assertSame('', DateHelper::format_date($invalidDate));
        }
    }

    public function testEpochIsAValidDate(): void
    {
        $originalTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $epoch = '1970-01-01 00:00:00';
            $this->assertSame('1970-01-01T00:00:00.000+00:00', DateHelper::format_datetime_cqm($epoch));
            $this->assertSame('19700101000000', DateHelper::format_datetime($epoch));
            $this->assertSame('19700101', DateHelper::format_date($epoch));
        } finally {
            date_default_timezone_set($originalTimezone);
        }
    }

    public function testQrdaUsesExistingUnknownEncodingForMalformedDates(): void
    {
        $renderer = new Cat1(new Patient());
        $missing = new Mustache_Context([]);
        $invalid = new Mustache_Context(['relevantDatetime' => 'not-a-date', 'birthDatetime' => 'not-a-date']);
        $epoch = new Mustache_Context(['relevantDatetime' => '1970-01-01 00:00:00']);
        $validBirth = new Mustache_Context(['birthDatetime' => '1970-01-02']);

        $this->assertSame("<effectiveTime nullFlavor='UNK'/>", $renderer->relevant_date_time_value($missing));
        $this->assertSame($renderer->relevant_date_time_value($missing), $renderer->relevant_date_time_value($invalid));
        $this->assertSame("<effectiveTime value='19700101000000'/>", $renderer->relevant_date_time_value($epoch));
        $this->assertSame($renderer->birth_date_time($missing), $renderer->birth_date_time($invalid));
        $this->assertSame("<birthTime value='19700102000000'/>", $renderer->birth_date_time($validBirth));
    }

    public function testRequiredEffectiveTimeRendersForUnknownAndKnownDates(): void
    {
        $templates = [
            'adverse event' => '2.16.840.1.113883.10.20.24.3.146',
            'immunization' => '2.16.840.1.113883.10.20.24.3.140',
        ];
        $cases = [
            'malformed' => ['not-a-date', '', 'UNK'],
            'zero placeholder' => ['0000-00-00 00:00:00', '', 'UNK'],
            'missing' => [null, '', 'UNK'],
            'epoch' => ['1970-01-01 00:00:00', '19700101000000', ''],
            'ordinary' => ['2024-06-15 14:03:02', '20240615140302', ''],
        ];
        $originalTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            foreach ($cases as $label => [$input, $value, $nullFlavor]) {
                $datetime = $input === null ? null : new DateTime(['date' => $input]);
                $patient = new Patient(['dataElements' => [
                    new AdverseEvent(['relevantDatetime' => $datetime]),
                    new ImmunizationAdministered(['relevantDatetime' => $datetime]),
                ]]);
                $renderer = new Cat1($patient);

                $xml = $renderer->renderCat1Xml();
                $this->assertIsString($xml, $label);
                $document = new DOMDocument();
                $this->assertTrue($document->loadXML($xml, LIBXML_NONET), $label);
                $xpath = new DOMXPath($document);
                $xpath->registerNamespace('cda', 'urn:hl7-org:v3');

                foreach ($templates as $name => $templateId) {
                    $case = "$name with $label date";
                    $timestamps = $xpath->query("//*[cda:templateId[@root='$templateId']]/cda:effectiveTime");
                    $this->assertNotFalse($timestamps, $case);
                    $this->assertCount(1, $timestamps, $case);
                    $timestamp = $timestamps->item(0);
                    $this->assertInstanceOf(DOMElement::class, $timestamp, $case);
                    $this->assertSame($value, $timestamp->getAttribute('value'), $case);
                    $this->assertSame($nullFlavor, $timestamp->getAttribute('nullFlavor'), $case);
                }
            }
        } finally {
            date_default_timezone_set($originalTimezone);
        }
    }
}
