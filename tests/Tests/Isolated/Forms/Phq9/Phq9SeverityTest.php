<?php

/**
 * Isolated tests for the PHQ-9 severity band used by the report.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Abedel Hamdan
 * @copyright Copyright (c) 2026 Abedel Hamdan
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Forms\Phq9;

use OpenEMR\Forms\Phq9\Phq9Severity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class Phq9SeverityTest extends TestCase
{
    /**
     * @return array<string, array{int, Phq9Severity}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function totalProvider(): array
    {
        return [
            'zero is its own band' => [0, Phq9Severity::None],
            'one point is minimal, not none' => [1, Phq9Severity::Minimal],
            'four points is minimal' => [4, Phq9Severity::Minimal],
            'five points is mild' => [5, Phq9Severity::Mild],
            'nine points is mild' => [9, Phq9Severity::Mild],
            'ten points is moderate' => [10, Phq9Severity::Moderate],
            'fourteen points is moderate' => [14, Phq9Severity::Moderate],
            'fifteen points is moderately severe' => [15, Phq9Severity::ModeratelySevere],
            'nineteen points is moderately severe' => [19, Phq9Severity::ModeratelySevere],
            'twenty points is severe' => [20, Phq9Severity::Severe],
            'maximum total is severe' => [27, Phq9Severity::Severe],
        ];
    }

    #[Test]
    #[DataProvider('totalProvider')]
    public function totalMapsToPublishedBand(int $total, Phq9Severity $expected): void
    {
        $this->assertSame($expected, Phq9Severity::fromTotal($total));
    }

    #[Test]
    public function positiveItemNineIsCalledOutInTheLowestBands(): void
    {
        $this->assertTrue(Phq9Severity::fromTotal(1)->showsItemNineNote(1));
        $this->assertTrue(Phq9Severity::fromTotal(4)->showsItemNineNote(3));
        $this->assertFalse(Phq9Severity::fromTotal(4)->showsItemNineNote(0));
    }

    #[Test]
    public function positiveItemNineNeedsNoExtraNoteAboveTheLowestBands(): void
    {
        $this->assertFalse(Phq9Severity::fromTotal(5)->showsItemNineNote(1));
        $this->assertFalse(Phq9Severity::fromTotal(20)->showsItemNineNote(3));
    }
}
