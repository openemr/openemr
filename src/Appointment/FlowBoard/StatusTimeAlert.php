<?php

/**
 * Determines whether a Flow Board status cell should display an over-limit time alert.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\FlowBoard;

final class StatusTimeAlert
{
    /**
     * An alert applies only while the patient has arrived and has not checked out
     * ($activeTimer), has a recorded status start time ($hasStartTime), a positive
     * alert threshold in minutes ($alertMinutes), and elapsed minutes at or above
     * that threshold ($elapsedMinutes).
     */
    public static function isOverLimit(
        bool $activeTimer,
        bool $hasStartTime,
        int|float $elapsedMinutes,
        int $alertMinutes,
    ): bool {
        return $activeTimer
            && $hasStartTime
            && $alertMinutes > 0
            && $elapsedMinutes >= $alertMinutes;
    }
}
