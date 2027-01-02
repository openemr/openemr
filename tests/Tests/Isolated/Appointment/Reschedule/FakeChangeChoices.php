<?php

/**
 * Fixed choices for each line of the hover box.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Reschedule;

use OpenEMR\Appointment\AppointmentReason;
use OpenEMR\Appointment\Reschedule\ChangeChoices;
use OpenEMR\Appointment\Reschedule\ChangeField;
use OpenEMR\Appointment\Reschedule\ChangeOption;
use OpenEMR\Appointment\Reschedule\RescheduleAppointment;

final class FakeChangeChoices implements ChangeChoices
{
    public function options(ChangeField $field, RescheduleAppointment $appointment): array
    {
        return match ($field) {
            ChangeField::Stop => [new ChangeOption('', 'None', ''), new ChangeOption('1', '1', '1'), new ChangeOption('2', '2', '2')],
            ChangeField::Time => [new ChangeOption('09:30', '9:30am', '9:30am–9:45am'), new ChangeOption('10:00', '10:00am', '10:00am–10:15am')],
            ChangeField::Provider => [new ChangeOption('7', 'Rivera, Alex', 'Alex Rivera'), new ChangeOption('8', 'Lee, Dana', 'Dana Lee')],
            ChangeField::Facility => [new ChangeOption('3', 'Main Clinic', 'Main Clinic'), new ChangeOption('4', 'East Clinic', 'East Clinic')],
            ChangeField::Category => [new ChangeOption('5', 'Office Visit', 'Office Visit'), new ChangeOption('9', 'Established Patient', 'Established Patient')],
            ChangeField::Status => [new ChangeOption('-', '- None', ''), new ChangeOption('@', '@ Arrived', '@ Arrived')],
            ChangeField::Comment, ChangeField::FollowupInterval, ChangeField::Reason => [],
            ChangeField::Order => [new ChangeOption('1', '#1', '1'), new ChangeOption('2', '#2', '2'), new ChangeOption('3', '#3', '3')],
        };
    }

    public function reason(RescheduleAppointment $appointment, string $text): AppointmentReason
    {
        return AppointmentReason::fromText($text, $appointment->reason, ['long code' => str_repeat('1', 256)]);
    }
}
