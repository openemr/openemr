<?php

/**
 * TrackerTime
 *
 * Keeps an appointment's Flow Board tracking with it when its start time changes on its day.
 * The calendar and the board find an appointment's patient_tracker row by its date and start
 * time, so a change to the start alone would leave the row (its status, room and encounter)
 * behind. Call it after the appointment's own start is written, in the same transaction.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\FlowBoard;

use Closure;
use OpenEMR\Common\Database\QueryUtils;

final readonly class TrackerTime
{
    /** @var Closure(string, array<int, int|string|null>): mixed */
    private Closure $execute;

    /**
     * @param callable(string, array<int, int|string|null>): mixed|null $execute runs a statement that changes rows
     */
    public function __construct(?callable $execute = null)
    {
        $this->execute = Closure::fromCallable($execute ?? QueryUtils::sqlStatementThrowException(...));
    }

    /**
     * Give the tracking of an appointment that started at $from the start $to (H:i:s).
     *
     * Only the row at the old start: an appointment can have other rows that day, left at
     * times it no longer has (the appointment dialog adds a row at a new time rather than
     * moving the old one), which the calendar doesn't match to it. For the same reason the row
     * stays behind when there is already one at the new start: with two, the calendar would
     * show the appointment twice.
     *
     * @param string $date Y-m-d
     */
    public function move(int $eventId, string $date, string $from, string $to): void
    {
        if ($from === $to) {
            return;
        }
        // MySQL refuses a subquery on the table an UPDATE changes, so this is a join.
        ($this->execute)(
            'UPDATE `patient_tracker` `t` LEFT JOIN `patient_tracker` `there` ON `there`.`eid` = `t`.`eid`'
            . ' AND `there`.`pid` = `t`.`pid` AND `there`.`apptdate` = `t`.`apptdate` AND `there`.`appttime` = ?'
            . ' SET `t`.`appttime` = ? WHERE `t`.`eid` = ? AND `t`.`apptdate` = ? AND `t`.`appttime` = ? AND `there`.`id` IS NULL',
            [$to, $to, $eventId, $date, $from]
        );
    }
}
