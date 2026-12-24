<?php

/**
 * Running total of the GAD-7 scores stored for one form.
 *
 * The score columns are free text, so only a value that names one of the
 * supported scores counts toward the total.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Samuele Pittore
 * @copyright Copyright (c) 2026 Samuele Pittore
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Forms;

final class Gad7Total
{
    private int $total = 0;

    private bool $hasIgnoredScore = false;

    /**
     * @param array<int, string> $supportedScores labels keyed by score, see Gad7Labels::$values
     */
    public function __construct(private readonly array $supportedScores)
    {
    }

    /**
     * Adds a stored score. An int or the same int written as a string counts;
     * anything else ("01", "2.5", "1e30", -5, null) is ignored and remembered.
     */
    public function add(mixed $score): void
    {
        foreach (array_keys($this->supportedScores) as $supported) {
            if ($score === $supported || $score === (string) $supported) {
                $this->total += $supported;
                return;
            }
        }
        $this->hasIgnoredScore = true;
    }

    public function value(): int
    {
        return $this->total;
    }

    /**
     * True when a score passed to add() did not count, so value() is a partial total.
     */
    public function hasIgnoredScore(): bool
    {
        return $this->hasIgnoredScore;
    }
}
