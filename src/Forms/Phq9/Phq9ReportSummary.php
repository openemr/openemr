<?php

/**
 * Total, severity and item 9 score read from a saved PHQ-9 row.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Abedel Hamdan
 * @copyright Copyright (c) 2026 Abedel Hamdan
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\Phq9;

final class Phq9ReportSummary
{
    private function __construct(
        public readonly int $total,
        public readonly float $itemNineScore,
        public readonly Phq9Severity $severity,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $itemKeys = [
            'interest_score',
            'hopeless_score',
            'sleep_score',
            'fatigue_score',
            'appetite_score',
            'failure_score',
            'focus_score',
            'psychomotor_score',
            'suicide_score',
        ];
        $total = 0.0;
        $itemNineScore = 0.0;
        foreach ($itemKeys as $key) {
            $value = $row[$key] ?? null;
            if (!is_numeric($value)) {
                continue;
            }
            $total += (float) $value;
            if ($key === 'suicide_score') {
                $itemNineScore = (float) $value;
            }
        }
        $total = (int) $total;
        return new self($total, $itemNineScore, Phq9Severity::fromTotal($total));
    }

    public function showsItemNineNote(): bool
    {
        return $this->severity->showsItemNineNote($this->itemNineScore);
    }
}
