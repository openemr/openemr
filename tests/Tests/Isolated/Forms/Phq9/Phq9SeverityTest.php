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

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Forms\Phq9\Phq9ReportSummary;
use OpenEMR\Forms\Phq9\Phq9Severity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class Phq9SeverityTest extends TestCase
{
    private bool $originalDisableTranslation = false;

    protected function setUp(): void
    {
        parent::setUp();
        $globals = OEGlobalsBag::getInstance();
        $this->originalDisableTranslation = $globals->getBoolean('disable_translation');
        $globals->set('disable_translation', true);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('disable_translation', $this->originalDisableTranslation);
        parent::tearDown();
    }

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

    /**
     * @return array<string, array{Phq9Severity, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function labelProvider(): array
    {
        return [
            'none' => [Phq9Severity::None, 'No depressive disorder'],
            'minimal' => [Phq9Severity::Minimal, 'Minimal depressive disorder'],
            'mild' => [Phq9Severity::Mild, 'Mild Depression'],
            'moderate' => [Phq9Severity::Moderate, 'Moderate Depression'],
            'moderately severe' => [Phq9Severity::ModeratelySevere, 'Moderately Severe Depression'],
            'severe' => [Phq9Severity::Severe, 'Severe Depression'],
        ];
    }

    #[Test]
    #[DataProvider('labelProvider')]
    public function eachBandHasItsReportLabel(Phq9Severity $severity, string $expected): void
    {
        $this->assertSame($expected, $severity->label());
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

    #[Test]
    public function savedRowWithOnlyItemNineScoredShowsTheNote(): void
    {
        $summary = Phq9ReportSummary::fromRow($this->row(['suicide_score' => 1]));

        $this->assertSame(1, $summary->total);
        $this->assertSame(1.0, $summary->itemNineScore);
        $this->assertSame(Phq9Severity::Minimal, $summary->severity);
        $this->assertSame('Minimal depressive disorder', $summary->severity->label());
        $this->assertTrue($summary->showsItemNineNote());
    }

    #[Test]
    public function savedRowWithOnlyItemOneScoredShowsNoNote(): void
    {
        $summary = Phq9ReportSummary::fromRow($this->row(['interest_score' => 1]));

        $this->assertSame(1, $summary->total);
        $this->assertSame(0.0, $summary->itemNineScore);
        $this->assertSame(Phq9Severity::Minimal, $summary->severity);
        $this->assertSame('Minimal depressive disorder', $summary->severity->label());
        $this->assertFalse($summary->showsItemNineNote());
    }

    #[Test]
    public function savedRowWithFractionalItemNineScoreShowsTheNote(): void
    {
        $summary = Phq9ReportSummary::fromRow($this->row(['suicide_score' => 0.5]));

        $this->assertSame(0, $summary->total);
        $this->assertSame(0.5, $summary->itemNineScore);
        $this->assertSame(Phq9Severity::None, $summary->severity);
        $this->assertTrue($summary->showsItemNineNote());
    }

    #[Test]
    public function savedRowTotalCountsOnlyTheNineScoredItems(): void
    {
        $summary = Phq9ReportSummary::fromRow($this->row([
            'suicide_score' => 1,
            'interest_extra_info' => 4,
            'difficulty' => 3,
        ]));

        $this->assertSame(1, $summary->total);
        $this->assertSame(Phq9Severity::Minimal, $summary->severity);
        $this->assertTrue($summary->showsItemNineNote());
    }

    /**
     * @param array<string, int|float> $scores
     * @return array<string, int|float>
     */
    private function row(array $scores): array
    {
        return array_merge([
            'interest_score' => 0,
            'hopeless_score' => 0,
            'sleep_score' => 0,
            'fatigue_score' => 0,
            'appetite_score' => 0,
            'failure_score' => 0,
            'focus_score' => 0,
            'psychomotor_score' => 0,
            'suicide_score' => 0,
            'difficulty' => 0,
        ], $scores);
    }
}
