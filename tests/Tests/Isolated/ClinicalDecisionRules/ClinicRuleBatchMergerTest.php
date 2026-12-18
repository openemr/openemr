<?php

/**
 * Isolated tests for combining the patient batches of a clinical decision rule report
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    doctorman <72957035+doctorman@users.noreply.github.com>
 * @copyright Copyright (c) 2026 doctorman <72957035+doctorman@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\ClinicalDecisionRules;

use OpenEMR\ClinicalDecisionRules\ClinicRuleBatchMerger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class ClinicRuleBatchMergerTest extends TestCase
{
    /**
     * @return array{is_sub: bool, total_patients: int, excluded: int, pass_filter: int, pass_target: int, percentage: string}
     */
    private static function row(bool $isSub, int $total, int $excluded, int $filter, int $target): array
    {
        return [
            'is_sub' => $isSub,
            'total_patients' => $total,
            'excluded' => $excluded,
            'pass_filter' => $filter,
            'pass_target' => $target,
            'percentage' => '',
        ];
    }

    private static function percentage(int $filter, int $excluded, int $target): string
    {
        return $filter > 0 && $filter !== $excluded
            ? number_format(($target / ($filter - $excluded)) * 100, 4) . '%'
            : '0%';
    }

    public function testFirstBatchIsKeptAsItIs(): void
    {
        $first = ['a' => self::row(false, 100, 10, 80, 40)];

        $this->assertSame($first, ClinicRuleBatchMerger::merge([], $first, self::percentage(...)));
    }

    public function testLaterBatchesAreAddedToEarlierOnes(): void
    {
        $sheet = [];
        $batches = [
            ['a' => self::row(false, 100, 10, 80, 40), 'b' => self::row(true, 0, 0, 0, 20)],
            ['a' => self::row(false, 100, 0, 50, 25), 'b' => self::row(true, 0, 0, 0, 10)],
            ['a' => self::row(false, 1, 0, 1, 1), 'b' => self::row(true, 0, 0, 0, 1)],
        ];
        foreach ($batches as $batch) {
            $sheet = ClinicRuleBatchMerger::merge($sheet, $batch, self::percentage(...));
        }

        $this->assertSame(201, $sheet['a']['total_patients']);
        $this->assertSame(10, $sheet['a']['excluded']);
        $this->assertSame(131, $sheet['a']['pass_filter']);
        $this->assertSame(66, $sheet['a']['pass_target']);
        $this->assertSame(self::percentage(131, 10, 66), $sheet['a']['percentage']);
        // A sub row adds only its target count and uses the filter and exclusion counts of the main row above it.
        $this->assertSame(0, $sheet['b']['total_patients']);
        $this->assertSame(31, $sheet['b']['pass_target']);
        $this->assertSame(self::percentage(131, 10, 31), $sheet['b']['percentage']);
    }

    public function testMainRowsWithoutAnIsSubKeyAreMainRows(): void
    {
        // The rule engine does not set is_sub on a main row; only sub rows carry it.
        $row = ['total_patients' => 40, 'excluded' => 0, 'pass_filter' => 20, 'pass_target' => 10, 'percentage' => ''];
        $merged = ClinicRuleBatchMerger::merge(['a' => $row], ['a' => $row], self::percentage(...));

        $this->assertSame(80, $merged['a']['total_patients']);
        $this->assertSame(40, $merged['a']['pass_filter']);
        $this->assertSame(20, $merged['a']['pass_target']);
        $this->assertSame(80, ClinicRuleBatchMerger::lastTotalPatients($merged));
    }

    public function testCqmPopulationAndExceptionCountsAreAdded(): void
    {
        $first = ['a' => self::row(false, 100, 0, 100, 50) + ['initial_population' => 100, 'exception' => 2]];
        $second = ['a' => self::row(false, 1, 0, 1, 1) + ['initial_population' => 1, 'exception' => 0]];
        $merged = ClinicRuleBatchMerger::merge($first, $second, self::percentage(...));

        $this->assertSame(101, $merged['a']['initial_population'] ?? null);
        $this->assertSame(2, $merged['a']['exception'] ?? null);
    }

    public function testInputsAreNotChanged(): void
    {
        $combined = ['a' => self::row(false, 100, 0, 50, 25)];
        $batch = ['a' => self::row(false, 100, 0, 50, 25)];
        ClinicRuleBatchMerger::merge($combined, $batch, self::percentage(...));

        $this->assertSame(100, $combined['a']['total_patients']);
        $this->assertSame(100, $batch['a']['total_patients']);
    }

    public function testLastTotalPatientsIsTheLastMainRow(): void
    {
        $sheet = [
            'a' => self::row(false, 150, 0, 0, 0),
            'b' => self::row(true, 0, 0, 0, 0),
            'c' => self::row(false, 120, 0, 0, 0),
            'd' => self::row(true, 0, 0, 0, 0),
        ];

        $this->assertSame(120, ClinicRuleBatchMerger::lastTotalPatients($sheet));
        $this->assertNull(ClinicRuleBatchMerger::lastTotalPatients([]));
    }
}
