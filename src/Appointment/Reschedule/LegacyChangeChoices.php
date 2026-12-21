<?php

/**
 * The hover box's choices, as the appointment dialog offers them: start times through the
 * calendar's day at its interval, active calendar providers, active service facilities (the
 * user's own when the calendar is limited to them), active appointment categories, statuses and
 * confirmations.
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
use OpenEMR\Appointment\Confirmation\ConfirmationChoices;
use OpenEMR\Appointment\Confirmation\ConfirmationLabel;
use OpenEMR\Appointment\VisitList\VisitListService;
use OpenEMR\Common\Database\QueryUtils;

final readonly class LegacyChangeChoices implements ChangeChoices
{
    /**
     * @param int      $dayStart        the calendar's first hour (schedule_start)
     * @param int      $dayEnd          the hour it ends (schedule_end)
     * @param int      $interval        minutes between start times (calendar_interval)
     * @param ?int     $facilityUserId  limit facilities to this user's, or null for all
     * @param bool     $withConfirmations whether confirmations are recorded (gbl_appt_confirmation):
     *                                    without it there is nothing to pick, so none is saved
     */
    public function __construct(
        private bool $twelveHour,
        private int $dayStart,
        private int $dayEnd,
        private int $interval,
        private ?int $facilityUserId,
        private VisitListService $visitLists,
        private bool $withConfirmations = false,
    ) {
    }

    public function options(ChangeField $field, RescheduleAppointment $appointment): array
    {
        return match ($field) {
            ChangeField::Order => $this->places($appointment->eventId),
            ChangeField::Stop => $this->stops($appointment->eventId),
            ChangeField::Time => $this->times($appointment->duration),
            ChangeField::Provider => self::providers(),
            ChangeField::Facility => $this->facilities(),
            ChangeField::Category => self::categories(),
            ChangeField::Status => self::statuses(),
            ChangeField::Confirmation => $this->withConfirmations ? self::confirmations() : [],
            // Typed, not picked.
            ChangeField::Comment => [],
        };
    }

    /**
     * None, then 1 to the number of patients on the patient's Visit List: patients at one
     * address share a stop, so a list never needs more stops than patients.
     *
     * @return list<ChangeOption>
     */
    private function stops(int $eventId): array
    {
        $list = $eventId > 0 ? $this->visitLists->listOf($eventId) : null;
        $options = [new ChangeOption('', xl('None'), '')];
        for ($stop = 1; $stop <= count($list->entries ?? []); $stop++) {
            $options[] = new ChangeOption((string) $stop, (string) $stop, (string) $stop);
        }
        return $options;
    }

    /**
     * @return list<ChangeOption>
     */
    private function times(int $duration): array
    {
        $format = $this->twelveHour ? 'g:ia' : 'H:i';
        $step = max(5, $this->interval);
        $start = new DateTimeImmutable('2000-01-01 00:00');
        $options = [];
        // Only the times it can start at and still end by the end of the day.
        $last = min(24, $this->dayEnd) * 60 - intdiv(max(0, $duration), 60);
        for ($minute = max(0, $this->dayStart) * 60; $minute < min(24, $this->dayEnd) * 60 && $minute <= $last; $minute += $step) {
            $time = $start->modify('+' . $minute . ' minutes');
            $label = $time->format($format);
            $text = $duration > 0 ? $label . '–' . $time->modify('+' . $duration . ' seconds')->format($format) : $label;
            $options[] = new ChangeOption($time->format('H:i'), $label, $text);
        }
        return $options;
    }

    /**
     * The places on the Visit List the patient is on: #1 to the number of patients on it.
     *
     * @return list<ChangeOption>
     */
    private function places(int $eventId): array
    {
        $list = $this->visitLists->listOf($eventId);
        $options = [];
        for ($place = 1; $place <= count($list->entries ?? []); $place++) {
            $options[] = new ChangeOption((string) $place, '#' . $place, (string) $place);
        }
        return $options;
    }

    /**
     * @return list<ChangeOption>
     */
    private static function providers(): array
    {
        $options = [];
        $rows = QueryUtils::fetchRecords(
            "SELECT `id`, `fname`, `lname` FROM `users` WHERE `username` != '' AND `authorized` = 1"
            . ' AND `calendar` = 1 AND `active` = 1 ORDER BY `lname`, `fname`'
        );
        foreach ($rows as $row) {
            $first = self::text($row['fname'] ?? null);
            $last = self::text($row['lname'] ?? null);
            $label = $first === '' ? $last : $last . ', ' . $first;
            // The box shows a provider as the calendar does: first name, then last.
            $options[] = new ChangeOption(self::id($row['id'] ?? null), $label, trim($first . ' ' . $last));
        }
        return $options;
    }

    /**
     * @return list<ChangeOption>
     */
    private function facilities(): array
    {
        $sql = 'SELECT `f`.`id`, `f`.`name` FROM `facility` `f` WHERE `f`.`service_location` = 1 AND `f`.`inactive` = 0';
        $binds = [];
        if ($this->facilityUserId !== null) {
            $sql .= " AND `f`.`id` IN (SELECT `facility_id` FROM `users_facility` WHERE `tablename` = 'users' AND `table_id` = ?)";
            $binds[] = $this->facilityUserId;
        }
        $options = [];
        foreach (QueryUtils::fetchRecords($sql . ' ORDER BY `f`.`name`', $binds) as $row) {
            $name = self::text($row['name'] ?? null);
            $options[] = new ChangeOption(self::id($row['id'] ?? null), $name, $name);
        }
        return $options;
    }

    /**
     * @return list<ChangeOption>
     */
    private static function categories(): array
    {
        $options = [];
        $rows = QueryUtils::fetchRecords(
            'SELECT `pc_catid`, `pc_catname` FROM `openemr_postcalendar_categories`'
            . ' WHERE `pc_active` = 1 AND `pc_cattype` = 0 ORDER BY `pc_seq`, `pc_catname`'
        );
        foreach ($rows as $row) {
            $name = xl_appt_category(self::text($row['pc_catname'] ?? null));
            $options[] = new ChangeOption(self::id($row['pc_catid'] ?? null), $name, $name);
        }
        return $options;
    }

    /**
     * The statuses in use, in the list's order; their titles carry their codes (@ Arrived). The
     * box shows no status (-) as no text, as the calendar's card does.
     *
     * @return list<ChangeOption>
     */
    private static function statuses(): array
    {
        $options = [];
        $rows = QueryUtils::fetchRecords(
            "SELECT `option_id`, `title` FROM `list_options` WHERE `list_id` = 'apptstat' AND `activity` = 1"
            . ' ORDER BY `seq`, `title`'
        );
        foreach ($rows as $row) {
            $code = self::text($row['option_id'] ?? null);
            $title = xl_list_label(self::text($row['title'] ?? null));
            $options[] = new ChangeOption($code, $title, $code === '-' ? '' : $title);
        }
        return $options;
    }

    /**
     * Not contacted yet, then the confirmations in use, in the list's order, each with its code
     * and name (L/M – Left message).
     *
     * @return list<ChangeOption>
     */
    private static function confirmations(): array
    {
        $options = [new ChangeOption('', xl('Not contacted'), '')];
        foreach (ConfirmationChoices::active() as $code => $title) {
            $label = ConfirmationLabel::of($code, $title);
            $options[] = new ChangeOption($code, $label, $label);
        }
        return $options;
    }

    private static function id(mixed $value): string
    {
        return is_int($value) ? (string) $value : self::text($value);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
