<?php

/**
 * The choices the hover box offers for a line of an appointment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

use OpenEMR\Appointment\AppointmentReason;

interface ChangeChoices
{
    /**
     * @return list<ChangeOption>
     */
    public function options(ChangeField $field, RescheduleAppointment $appointment): array;

    /**
     * The appointment's reasons as $text would save them, each with its code.
     */
    public function reason(RescheduleAppointment $appointment, string $text): AppointmentReason;
}
