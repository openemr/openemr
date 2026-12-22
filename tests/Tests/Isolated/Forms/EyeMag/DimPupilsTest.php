<?php

/**
 * Tests when the eye exam's dim pupils panel opens with saved sizes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Forms\EyeMag;

use OpenEMR\Forms\EyeMag\DimPupils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DimPupilsTest extends TestCase
{
    /**
     * @param list<?string> $sizes
     */
    #[DataProvider('sizesProvider')]
    public function testAnyMeasured(array $sizes, bool $expected): void
    {
        self::assertSame($expected, DimPupils::anyMeasured(...$sizes));
    }

    /**
     * @return array<string, array{list<?string>, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function sizesProvider(): array
    {
        return [
            'nothing saved' => [[null, null, null, null], false],
            'empty strings' => [['', '', '', ''], false],
            'right eye only' => [['5', null, null, null], true],
            'left eye second size only' => [[null, '', null, '3'], true],
            'zero counts as a size' => [['0', null, null, null], true],
        ];
    }
}
