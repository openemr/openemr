<?php

/**
 * Isolated tests for global functions in library/global_functions.inc.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\library;

use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[Small]
final class GlobalFunctionsTest extends TestCase
{
    /**
     * Globals this test changed, with whether each was set and its prior value.
     *
     * @var array<string, array{bool, mixed}>
     */
    private array $savedGlobals = [];

    protected function tearDown(): void
    {
        $globals = OEGlobalsBag::getInstance();
        foreach ($this->savedGlobals as $key => [$wasSet, $value]) {
            if ($wasSet) {
                $globals->set($key, $value);
            } else {
                $globals->remove($key);
            }
        }
        $this->savedGlobals = [];
    }

    /**
     * @return array{?string, ?string, ?string}[]
     */
    public static function dateProvider(): array
    {
        return [
            'null uses default' => [null, 'default', 'default'],
            'empty string uses default' => ['', 'default', 'default'],
            'invalid uses default' => ['notadate', 'default', 'default'],
            'default can be null' => ['notadate', null, null],
            // DMY format with various separators (test env uses DMY, not MDY)
            '01/02/2023 (slash)' => ['01/02/2023', null, '2023-02-01'],
            '01-02-2023 (dash)' => ['01-02-2023', null, '2023-02-01'],
            '01.02.2023 (dot)' => ['01.02.2023', null, '2023-02-01'],

            // Two-digit year handling: 00-09 → 2000-2009
            '1/2/00' => ['1/2/00', null, '2000-02-01'],
            '1/2/05' => ['1/2/05', null, '2005-02-01'],
            '1/2/09' => ['1/2/09', null, '2009-02-01'],

            // Two-digit year handling: 10-99 → 1910-1999
            '1/2/10' => ['1/2/10', null, '1910-02-01'],
            '1/2/87' => ['1/2/87', null, '1987-02-01'],
            '1/2/99' => ['1/2/99', null, '1999-02-01'],

            // Without leading zeros
            '1/2/2023' => ['1/2/2023', null, '2023-02-01'],
            '31/12/2023' => ['31/12/2023', null, '2023-12-31'],

            // YYYY/MM/DD format (first part > 99)
            '2023/01/15' => ['2023/01/15', null, '2023-01-15'],
            '2023-06-30' => ['2023-06-30', null, '2023-06-30'],
            '100/01/01' => ['100/01/01', null, '0100-01-01'],

            // All zeros produces 0000-00-00 (skips year adjustment)
            '0/0/0' => ['0/0/0', null, '0000-00-00'],
            '00/00/00' => ['00/00/00', null, '0000-00-00'],

            // Whitespace handling
            '  01/02/2023  ' => ['  01/02/2023  ', null, '2023-02-01'],

            // Three-digit years (< 1000 → +1900, then < 1910 → +100)
            '1/2/100' => ['1/2/100', null, '2000-02-01'],
            '1/2/900' => ['1/2/900', null, '2800-02-01'],
        ];
    }

    #[DataProvider('dateProvider')]
    public function testFixDate(?string $input, mixed $default, mixed $expected): void
    {
        $result = fixDate($input, $default);
        self::assertSame($expected, $result);
    }

    /**
     * Rows are date_display_format, phone_country_code, input, expected.
     * date_display_format 0 is YYYY-MM-DD, 1 is MM/DD/YYYY, 2 is DD/MM/YYYY.
     *
     * @return array<string, array{string, string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function dateOrderProvider(): array
    {
        return [
            // The MDY setting wins over a non-US country code
            'MDY setting, slash' => ['1', '44', '01/02/2023', '2023-01-02'],
            'MDY setting, dash' => ['1', '44', '12-31-2023', '2023-12-31'],
            'MDY setting, no leading zeros' => ['1', '44', '1/2/2023', '2023-01-02'],
            'MDY setting, two-digit year' => ['1', '44', '1/2/05', '2005-01-02'],
            'MDY setting, year first' => ['1', '44', '2023-06-30', '2023-06-30'],

            // The DMY setting wins over the US country code
            'DMY setting' => ['2', '1', '01/02/2023', '2023-02-01'],

            // With the YMD setting, the country code picks the order of a non-ISO date
            'YMD setting, US country code' => ['0', '1', '01/02/2023', '2023-01-02'],
            'YMD setting, other country code' => ['0', '44', '01/02/2023', '2023-02-01'],
        ];
    }

    #[DataProvider('dateOrderProvider')]
    public function testFixDateFollowsSiteDateOrder(
        string $dateDisplayFormat,
        string $phoneCountryCode,
        string $input,
        string $expected,
    ): void {
        $this->setGlobal('date_display_format', $dateDisplayFormat);
        $this->setGlobal('phone_country_code', $phoneCountryCode);

        self::assertSame($expected, fixDate($input));
    }

    /**
     * @return array<string, array{string, string}> the name, then the name capitalized
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function nameProvider(): array
    {
        return [
            'ASCII' => ['SMITH', 'Smith'],
            'two words' => ['MARY ANN', 'Mary Ann'],
            'two words split by a tab' => ["MARY\tANN", "Mary\tAnn"],
            'two words split by a carriage return' => ["MARY\rANN", "Mary\rAnn"],
            'two words split by a line feed' => ["MARY\nANN", "Mary\nAnn"],
            'two words split by a vertical tab' => ["MARY\vANN", "Mary\vAnn"],
            'two words split by a form feed' => ["MARY\fANN", "Mary\fAnn"],
            'two words split by a no-break space' => ["MARY\u{00A0}ANN", "Mary\u{00A0}Ann"],
            'an invalid UTF-8 byte' => ["MU\xD1OZ", 'Mu?oz'],
            'hyphen' => ['SMITH-JONES', 'Smith-Jones'],
            'slash' => ['SMITH/JONES', 'Smith/Jones'],
            'a letter after a digit' => ['BABY 2ND', 'Baby 2nd'],
            'apostrophe' => ["O'NEIL", "O'Neil"],
            'UTF-8 letters' => ['MUÑOZ', 'Muñoz'],
            'UTF-8 letter after an apostrophe' => ["D'ÉTIENNE", "D'Étienne"],
        ];
    }

    #[DataProvider('nameProvider')]
    public function testUcname(string $name, string $expected): void
    {
        self::assertSame($expected, ucname($name));
    }

    private function setGlobal(string $key, string $value): void
    {
        $globals = OEGlobalsBag::getInstance();
        $this->savedGlobals[$key] ??= [$globals->has($key), $globals->get($key)];
        $globals->set($key, $value);
    }
}
