<?php

/**
 * Smoking-status codes written into the Eye Exam issue editor's script.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Forms\EyeMag;

use OpenEMR\Common\Utils\Json;
use OpenEMR\Forms\EyeMag\SmokingStatusCodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SmokingStatusCodesTest extends TestCase
{
    public function testStockCodesBecomeAnObject(): void
    {
        $literal = SmokingStatusCodes::scriptLiteral([
            '1' => 'SNOMED-CT:449868002',
            '2' => 'SNOMED-CT:428041000124106',
        ]);

        self::assertSame('{"1":"SNOMED-CT:449868002","2":"SNOMED-CT:428041000124106"}', $literal);
    }

    public function testNoCodesGiveAnEmptyObject(): void
    {
        self::assertSame('{}', SmokingStatusCodes::scriptLiteral([]));
    }

    #[DataProvider('entryProvider')]
    public function testEntryStaysOneKeyAndOneValue(string $optionId, string $code): void
    {
        $literal = SmokingStatusCodes::scriptLiteral([$optionId => $code]);

        self::assertSame([$optionId => $code], Json::decode($literal));
        self::assertDoesNotMatchRegularExpression('/[<>&\']/', $literal);
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function entryProvider(): array
    {
        return [
            'trailing backslash in the ID' => ['x\\', ']+alert(1)//'],
            'apostrophes' => ["former's", "it's"],
            'double quotes' => ['a"b', 'c"d'],
            'closing script tag' => ['current', '</script><script>alert(1)</script>'],
            'comment opener' => ['never', '<!--'],
            'ampersand entity' => ['&#039;', '&amp;'],
        ];
    }
}
