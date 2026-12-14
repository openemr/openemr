<?php

/**
 * StatusTracker
 *
 * Records a status an appointment was just given in the hover box for the Flow Board.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

interface StatusTracker
{
    /**
     * @param string $status the status the appointment now has (apptstat option_id)
     */
    public function track(int $eventId, string $status): void;
}
