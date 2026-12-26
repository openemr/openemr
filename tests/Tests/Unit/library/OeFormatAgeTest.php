<?php

/**
 * Test cases for the formatting.inc.php oeFormatAge function
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Steve-Wiig <322563348+Steve-Wiig@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Steve-Wiig
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Unit\library;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class OeFormatAgeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // xl() short-circuits to xlCleanup() when this flag is set, skipping the
        // DB translation lookup (sqlStatementNoLog) unavailable in isolated tests.
        $GLOBALS['temp_skip_translations'] = true;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['temp_skip_translations']);
        parent::tearDown();
    }

    public static function ageCases(): array
    {
        return [
            '1 month singular' => ['2026-11-13', '2026-12-13', 0, '1 month'],
            '6 months plural'  => ['2026-06-13', '2026-12-13', 0, '6 months'],
            '23 months plural' => ['2025-01-13', '2026-12-13', 0, '23 months'],
            'adult 30 years'   => ['1996-12-13', '2026-12-13', 0, '30'],
        ];
    }

    #[Test]
    #[DataProvider('ageCases')]
    public function monthAgesHaveLeadingSpace(string $dob, string $now, int $format, string $expected): void
    {
        $actual = (string) oeFormatAge($dob, $now, $format);
        $this->assertSame($expected, $actual);
    }
}
