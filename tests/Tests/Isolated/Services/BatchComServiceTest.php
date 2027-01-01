<?php

/**
 * BatchComServiceTest.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use OpenEMR\Services\BatchComService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BatchComServiceTest extends TestCase
{
    /**
     * @return array<string, array{mixed, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function dateFormatProvider(): array
    {
        return [
            'empty string is valid' => ['', true],
            'null is valid' => [null, true],
            'zero date is valid' => ['0000-00-00', true],
            'ordinary date' => ['2024-02-29', true],
            'year 1900 is too early' => ['1900-06-15', false],
            'year 1901 is accepted' => ['1901-01-01', true],
            'impossible day' => ['2024-02-30', false],
            'impossible month' => ['2024-13-01', false],
            'not a date' => ['not-a-date', false],
            'missing parts' => ['2024-02', false],
            'array input' => [['2024-02-29'], false],
        ];
    }

    #[Test]
    #[DataProvider('dateFormatProvider')]
    public function checkDateFormatKeepsLegacyOutcomes(mixed $date, bool $expected): void
    {
        $this->assertSame($expected, BatchComService::checkDateFormat($date));
    }

    /**
     * @return array<string, array{mixed, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function ageProvider(): array
    {
        return [
            'empty string is valid' => ['', true],
            'null is valid' => [null, true],
            'digits' => ['42', true],
            'surrounding spaces are trimmed' => [' 42 ', true],
            'integer' => [42, true],
            'letters' => ['4a', false],
            'negative' => ['-1', false],
            'decimal' => ['4.5', false],
            'array input' => [['42'], false],
        ];
    }

    #[Test]
    #[DataProvider('ageProvider')]
    public function checkAgeKeepsLegacyOutcomes(mixed $age, bool $expected): void
    {
        $this->assertSame($expected, BatchComService::checkAge($age));
    }

    #[Test]
    public function checkSelectIsStrict(): void
    {
        $this->assertTrue(BatchComService::checkSelect('Male', ['Any', 'Male', 'Female']));
        $this->assertTrue(BatchComService::checkSelect('Any', ['Any', 'Male', 'Female']));
        $this->assertFalse(BatchComService::checkSelect('Other', ['Any', 'Male', 'Female']));
        // Strict comparison: the string '1' does not match the integer 1.
        $this->assertFalse(BatchComService::checkSelect('1', [1, 2]));
        $this->assertTrue(BatchComService::checkSelect(1, [1, 2]));
        // Associative choices (sort_by) are searched by value, not by key.
        $sortBy = ['Zip Code' => 'patient_data.postal_code', 'Last Name' => 'patient_data.lname'];
        $this->assertTrue(BatchComService::checkSelect('patient_data.lname', $sortBy));
        $this->assertFalse(BatchComService::checkSelect('Last Name', $sortBy));
    }

    #[Test]
    public function whereOrAndStartsWithWhereThenAnd(): void
    {
        $this->assertSame('WHERE ', BatchComService::whereOrAnd(''));
        $this->assertSame('WHERE ', BatchComService::whereOrAnd(null));
        $this->assertSame('AND ', BatchComService::whereOrAnd('WHERE '));
        $this->assertSame('AND ', BatchComService::whereOrAnd('AND '));
        $this->assertSame('AND ', BatchComService::whereOrAnd('anything else'));
    }

    #[Test]
    public function buildCsvWritesHeaderKeysThenValues(): void
    {
        $rows = [
            ['fname' => 'Ann', 'lname' => 'Lee'],
            ['fname' => 'Bob', 'lname' => 'Ray'],
        ];

        $this->assertSame(
            "\"fname\",\"lname\"\n\"Ann\",\"Lee\"\n\"Bob\",\"Ray\"\n",
            BatchComService::buildCsv($rows)
        );
    }

    #[Test]
    public function buildCsvEscapesCellsAndHandlesEmptyResult(): void
    {
        $this->assertSame('', BatchComService::buildCsv([]));
        // csvEscape() strips formula-leading characters and quotes every cell.
        $this->assertSame(
            "\"name\"\n\"SUM(A1)\"\n\"\"\n",
            BatchComService::buildCsv([['name' => '=SUM(A1)'], ['name' => null]])
        );
    }

    #[Test]
    public function generateCsvReturnsDownloadResponse(): void
    {
        $response = BatchComService::generateCsv(false);

        $this->assertSame('', $response->getContent());
        $this->assertSame('text/comma-separated-values', $response->headers->get('Content-Type'));
        $this->assertMatchesRegularExpression(
            '/^attachment; filename=CSVdata-\d{4}-\d{2}-\d{2}:\d{2}:\d{2}:\d{2}\.csv$/',
            (string) $response->headers->get('Content-Disposition')
        );
    }

    #[Test]
    public function buildCsvSerialisesRowsFromAGenerator(): void
    {
        $rows = static function (): \Generator {
            yield ['fname' => 'Ann', 'lname' => 'Lee'];
            yield ['fname' => 'Bob', 'lname' => 'Ray'];
        };

        $this->assertSame(
            "\"fname\",\"lname\"\n\"Ann\",\"Lee\"\n\"Bob\",\"Ray\"\n",
            BatchComService::buildCsv($rows())
        );
    }
}
