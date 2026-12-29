<?php

/**
 * GAD-7 severity enum for classifying the total score
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    jmanuellb <jmanuellb@users.noreply.github.com>
 * @copyright Copyright (c) 2026 jmanuellb
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Forms;

enum Gad7Severity
{
    // Cut-points from Spitzer et al. 2006, https://doi.org/10.1001/archinte.166.10.1092
    // Keep in sync with update_score() in interface/forms/gad7/gad7_javasrc.js
    public const MILD_LOWER_BOUND = 5;
    public const MODERATE_LOWER_BOUND = 10;
    public const SEVERE_LOWER_BOUND = 15;

    case None;
    case Mild;
    case Moderate;
    case Severe;

    /**
     * Determine the severity from a GAD-7 total
     */
    public static function fromTotal(int|float $total): self
    {
        return match (true) {
            $total >= self::SEVERE_LOWER_BOUND => self::Severe,
            $total >= self::MODERATE_LOWER_BOUND => self::Moderate,
            $total >= self::MILD_LOWER_BOUND => self::Mild,
            default => self::None,
        };
    }

    /**
     * Get the translated display label
     */
    public function label(): string
    {
        return match ($this) {
            self::None => xl('No anxiety disorder'),
            self::Mild => xl('Mild anxiety disorder'),
            self::Moderate => xl('Moderate anxiety disorder'),
            self::Severe => xl('Severe anxiety disorder'),
        };
    }
}
