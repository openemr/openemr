<?php

/**
 * Isolated tests for the measure id used in QRDA export file names
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Cqm;

use OpenEMR\Cqm\QrdaControllers\MeasureFileName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MeasureFileNameTest extends TestCase
{
    #[DataProvider('measureProvider')]
    public function testFromMeasure(mixed $measure, ?string $expected): void
    {
        self::assertSame($expected, MeasureFileName::fromMeasure($measure));
    }

    /**
     * @return array<string, array{mixed, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function measureProvider(): array
    {
        return [
            'id' => ['CMS22v13', 'CMS22v13'],
            'dot inside the id' => ['CMS22.13', 'CMS22.13'],
            'measure row' => [['measure_id' => 'CMS69v13', 'title' => 'BMI'], 'CMS69v13'],
            'measure row without an id' => [['title' => 'BMI'], null],
            'measure row with a path' => [['measure_id' => '../CMS69v13'], null],
            'empty' => ['', null],
            'null' => [null, null],
            'not a string' => [22, null],
            'current directory' => ['.', null],
            'parent directory' => ['..', null],
            'hidden file' => ['.CMS22v13', null],
            'slash' => ['x/../../CMS22v13', null],
            'backslash' => ['x\\CMS22v13', null],
            'asterisk' => ['*', null],
            'question mark' => ['CMS22v1?', null],
            'brackets' => ['CMS22v1[34]', null],
            'null byte' => ['CMS22' . chr(0) . 'x', null],
            'trailing newline' => ['CMS22v13' . PHP_EOL, null],
            'quote' => ['CMS22"v13', null],
        ];
    }

    #[DataProvider('measuresProvider')]
    public function testZipLabel(mixed $measures, string $expected): void
    {
        self::assertSame($expected, MeasureFileName::zipLabel($measures));
    }

    /**
     * @return array<string, array{mixed, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function measuresProvider(): array
    {
        return [
            'one id' => [['CMS22v13'], 'CMS22v13'],
            'one measure row' => [[['measure_id' => 'CMS69v13']], 'CMS69v13'],
            'one measure under another key' => [[3 => 'CMS22v13'], 'CMS22v13'],
            'one id with a path' => [['x/../../CMS22v13'], 'measures'],
            'several' => [['CMS22v13', 'CMS69v13'], 'measures'],
            'none' => [[], 'measures'],
            'null' => [null, 'measures'],
        ];
    }
}
