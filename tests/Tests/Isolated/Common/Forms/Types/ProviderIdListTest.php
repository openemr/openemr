<?php

/**
 * Isolated tests for ProviderIdList
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Forms\Types;

use OpenEMR\Common\Forms\Types\ProviderIdList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProviderIdListTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('storedValueProvider')]
    public function testFromStoredValueReturnsCanonicalIds(string $storedValue, array $expected): void
    {
        self::assertSame($expected, ProviderIdList::fromStoredValue($storedValue));
    }

    /**
     * @return array<string, array{string, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function storedValueProvider(): array
    {
        return [
            'plain ids' => ['1|2', ['1', '2']],
            'spaces around an id' => ['1| 2 ', ['1', '2']],
            'leading zeros' => ['1|02', ['1', '2']],
            'single id' => ['7', ['7']],
            'empty value' => ['', ['']],
        ];
    }
}
