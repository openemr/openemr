<?php

/**
 * RescheduleAppointment
 *
 * What moving an appointment to another date needs to know about it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

use DateTimeImmutable;

final readonly class RescheduleAppointment
{
    /**
     * @param int  $patientId   0 when it has no patient
     * @param int  $groupId     0 when it is not a group session
     * @param bool $repeats     a repeating appointment (pc_recurrtype other than 0)
     * @param bool $hasCopies   one of several providers' copies (pc_multiple)
     * @param bool $onVisitList a Visit List patient (pc_visit_list)
     */
    public function __construct(
        public int $eventId,
        public int $patientId,
        public int $groupId,
        public DateTimeImmutable $date,
        public bool $repeats,
        public bool $hasCopies,
        public bool $onVisitList,
        public ?int $visitStop,
    ) {
    }
}
