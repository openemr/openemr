<?php

/**
 * What the hover box of a calendar event shows: the box that opens when the pointer rests on an
 * appointment, a Visit List patient or a Visit List block in the day, week and month views, or
 * when one of them gets keyboard focus. It replaces the plain-text tooltip with labeled lines and
 * buttons to edit the appointment and open the patient's chart.
 *
 * Each card is a small array the templates write into a data-hover attribute as JSON. The values
 * are plain text: the box sets them as text, never as HTML. Labels are not repeated per card; the
 * calendar's script has them once, by field key.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\PostCalendar\ViewModel;

use DateTimeImmutable;
use OpenEMR\Appointment\Reschedule\RescheduleInterval;
use OpenEMR\Appointment\VisitList\VisitListEntry;

/**
 * @phpstan-import-type AppointmentStatus from VisitListDayColumn
 * @phpstan-type RescheduleOption array{label: string, date: string, dateText: string}
 * @phpstan-type RescheduleOffer array{eid: int, from: string, options: list<RescheduleOption>}
 * @phpstan-type ChangeValues array{order?: string, stop?: string, time: string, provider: string, facility: string, category?: string, status?: string, comment?: string, followup?: string, reason?: string, duration?: string}
 * @phpstan-type HoverCardData array{
 *     kind: 'patient'|'group'|'event'|'block',
 *     heading: string,
 *     pid: int,
 *     gid: int,
 *     fields: array<string, string>,
 *     reschedule?: RescheduleOffer,
 *     change?: ChangeValues
 * }
 */
final readonly class CalendarHoverCard
{
    /** Appointment status that means no status was set (apptstat list). */
    private const NO_STATUS = '-';

    /** Categories whose events show their own title rather than the category name. */
    private const TITLED_CATEGORIES = [6, 7];

    /**
     * @param array<string, AppointmentStatus> $statuses appointment statuses by option_id
     */
    public function __construct(
        private array $statuses,
        private bool $isTwelveHourFormat,
    ) {
    }

    /**
     * The card of an event in the timed grid or a month cell.
     *
     * An event the viewer may only see as busy (another user's, shared as busy) shows its time
     * and provider and nothing about its patient.
     *
     * @param array<string, mixed> $event the event as the calendar loads it
     * @param string               $date  the date it is shown on (Y-m-d): a repeating event's
     *                                    occurrence, not the date the series starts
     * @return HoverCardData
     */
    public function forEvent(array $event, string $date): array
    {
        $catid = self::int($event['catid'] ?? null);
        $pid = self::int($event['pid'] ?? null);
        $gid = self::int($event['gid'] ?? null);
        $category = self::string($event['catname'] ?? null);

        $fields = [
            'date' => self::date($date),
            'time' => $this->time($event),
            'provider' => self::string($event['provider_name'] ?? null),
            'facility' => self::facility($event),
        ];

        if (($event['busy_only'] ?? false) === true) {
            return [
                'kind' => 'event',
                'heading' => self::text(self::string($event['title'] ?? null)),
                'pid' => 0,
                'gid' => 0,
                'fields' => self::filled($fields),
            ];
        }

        if ($gid > 0) {
            $kind = 'group';
            $heading = self::string($event['group_name'] ?? null);
            $fields['category'] = $category;
            $fields['status'] = $this->status($event);
        } elseif ($pid > 0) {
            $kind = 'patient';
            $heading = self::patientName($event);
            $fields['category'] = $category;
            $fields['status'] = $this->status($event);
            $fields['room'] = self::string($event['hover_room'] ?? null);
            $fields += self::patientFields($event);
        } else {
            $kind = 'event';
            $title = self::text(self::string($event['title'] ?? null));
            $heading = in_array($catid, self::TITLED_CATEGORIES, true) && $title !== '' ? $title : $category;
        }

        $fields['reason'] = $kind === 'patient' ? self::string($event['hover_reason'] ?? null) : '';
        $fields['comment'] = self::comment($event);
        $fields['followup'] = $kind === 'patient' ? self::followup($event) : '';
        $fields['repeats'] = self::int($event['recurrtype'] ?? null) > 0 ? xl('Repeating appointment') : '';

        $card = [
            'kind' => $kind,
            'heading' => $heading,
            'pid' => $kind === 'patient' ? $pid : 0,
            'gid' => $kind === 'group' ? $gid : 0,
            'fields' => self::filled($fields),
        ];
        $offer = $kind === 'patient' ? self::reschedule($event, $date) : null;
        if ($offer !== null) {
            $card['reschedule'] = $offer;
            $card['change'] = self::change($event, false);
        }
        return $card;
    }

    /**
     * The card of a patient on a Visit List: the list and the patient's place on it in place of
     * a time, since the patient has none of their own.
     *
     * @param array<string, mixed> $event     the patient's appointment as the calendar loads it
     * @param string               $listLabel the list's title and time range
     * @param string               $date      the date the list is shown on (Y-m-d)
     * @return HoverCardData
     */
    public function forVisitListPatient(array $event, VisitListEntry $entry, string $listLabel, string $date): array
    {
        if (($event['busy_only'] ?? false) === true) {
            // The same card as any busy-only event: no patient, no list place, no reschedule.
            return $this->forEvent($event, $date);
        }

        $fields = [
            'visitList' => $listLabel,
            'order' => $entry->sequence === null ? '' : (string) $entry->sequence,
            'stop' => $entry->stop === null ? '' : (string) $entry->stop,
            'date' => self::date($date),
            'provider' => self::string($event['provider_name'] ?? null),
            'facility' => self::facility($event),
            'category' => self::string($event['catname'] ?? null),
            'status' => $this->status($event),
            'room' => self::string($event['hover_room'] ?? null),
        ];
        $fields += self::patientFields($event);
        $fields['reason'] = self::string($event['hover_reason'] ?? null);
        $fields['comment'] = self::comment($event);
        $fields['followup'] = self::followup($event);

        $card = [
            'kind' => 'patient',
            'heading' => self::patientName($event),
            'pid' => $entry->patientId,
            'gid' => 0,
            'fields' => self::filled($fields),
        ];
        $offer = self::reschedule($event, $date);
        if ($offer !== null) {
            $card['reschedule'] = $offer;
            // Its place and stop on the list, as well as the lines an appointment's box changes;
            // none (NULL or 0, as the save reads it) is ''.
            $card['change'] = [
                'order' => $entry->sequence !== null && $entry->sequence > 0 ? (string) $entry->sequence : '',
                'stop' => $entry->stop !== null && $entry->stop > 0 ? (string) $entry->stop : '',
            ] + self::change($event, true);
        }
        return $card;
    }

    /**
     * The card of a Visit List block's header.
     *
     * @param array<string, mixed> $event     the block as the calendar loads it
     * @param string               $title     the list's title
     * @param string               $timeLabel the block's time range
     * @param int                  $count     the patients shown on the list
     * @param string               $date      the date the block is shown on (Y-m-d)
     * @return HoverCardData
     */
    public function forVisitListBlock(array $event, string $title, string $timeLabel, int $count, string $date): array
    {
        $fields = [
            'date' => self::date($date),
            'time' => $timeLabel,
            'provider' => self::string($event['provider_name'] ?? null),
            'facility' => self::facility($event),
            'patients' => (string) $count,
            'comment' => self::comment($event),
            'repeats' => self::int($event['recurrtype'] ?? null) > 0 ? xl('Repeating appointment') : '',
        ];

        $card = [
            'kind' => 'block',
            'heading' => $title,
            'pid' => 0,
            'gid' => 0,
            'fields' => self::filled($fields),
        ];
        // Its date, time, provider and facility change as an appointment's do, and its patients
        // go with it; its category, status and comment are left to the dialog.
        $offer = self::reschedule($event, $date);
        if ($offer !== null) {
            $change = self::change($event, false);
            $card['reschedule'] = $offer;
            $card['change'] = ['time' => $change['time'], 'provider' => $change['provider'], 'facility' => $change['facility']];
        }
        return $card;
    }

    /**
     * The reschedule menu of a patient's appointment: the date it is shown on and the preset
     * dates (1 week, 2 weeks, 4 weeks, 2 months). Null for a repeating appointment, which
     * the box can't move (the dialog asks which dates to change). The server checks again.
     *
     * @param array<string, mixed> $event
     * @return RescheduleOffer|null
     */
    private static function reschedule(array $event, string $date): ?array
    {
        $eventId = self::int($event['eid'] ?? null);
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($eventId <= 0 || $from === false || self::int($event['recurrtype'] ?? null) !== 0) {
            return null;
        }
        $options = [];
        foreach (RescheduleInterval::cases() as $interval) {
            $to = $interval->after($from);
            $options[] = [
                'label' => xl($interval->label()),
                'date' => $to->format('Y-m-d'),
                'dateText' => self::shortDate($to),
            ];
        }
        return ['eid' => $eventId, 'from' => $from->format('Y-m-d'), 'options' => $options];
    }

    /**
     * A date as the short day name and the user's short date format: "Mon 03/16/2026".
     */
    /**
     * The values of the lines the box can change (see AppointmentChange), as it posts them.
     * The time is '' when it can't be changed: a Visit List patient's or an all-day one's. The
     * duration (seconds) lets a drag's Undo give a timed appointment put on a list its length back.
     *
     * @param array<array-key, mixed> $event
     * @return ChangeValues
     */
    private static function change(array $event, bool $onVisitList): array
    {
        $allDay = self::int($event['alldayevent'] ?? null) === 1;
        $start = self::string($event['startTime'] ?? null);
        $row = $event['facility_row'] ?? null;
        $change = [
            'time' => $onVisitList || $allDay || preg_match('/^\d{2}:\d{2}/', $start) !== 1 ? '' : substr($start, 0, 5),
            'provider' => (string) self::int($event['aid'] ?? null),
            'facility' => (string) self::int(is_array($row) ? ($row['id'] ?? null) : null),
            'category' => (string) self::int($event['catid'] ?? null),
            'status' => self::string($event['apptstatus'] ?? null),
            // As stored, so a save can tell whether someone else changed it meanwhile.
            'comment' => self::string($event['comment_raw'] ?? null),
            'followup' => self::followup($event),
            'duration' => (string) max(0, self::int($event['duration'] ?? null)),
        ];
        // A follow-up interval the box doesn't show isn't offered to change either.
        if (self::followupHidden($event)) {
            unset($change['followup']);
        }
        // Set only while the box shows reasons (CalendarHoverDetails), '' for none.
        if (is_string($event['hover_reason'] ?? null)) {
            $change['reason'] = $event['hover_reason'];
        }
        return $change;
    }

    /**
     * The appointment's follow-up interval, or '' when it has none or the box doesn't show it.
     *
     * @param array<array-key, mixed> $event
     */
    private static function followup(array $event): string
    {
        return self::followupHidden($event) ? '' : self::string($event['hover_followup'] ?? null);
    }

    /**
     * Whether the box leaves out the follow-up interval: CalendarHoverDetails marks every
     * appointment so when Show Appointment Follow-up Interval (gbl_appt_followup_interval) is off.
     *
     * @param array<array-key, mixed> $event
     */
    private static function followupHidden(array $event): bool
    {
        return ($event['hover_followup_hidden'] ?? false) === true;
    }

    private static function shortDate(DateTimeImmutable $date): string
    {
        $day = match ($date->format('D')) {
            'Sun' => xl('Sun'),
            'Mon' => xl('Mon'),
            'Tue' => xl('Tue'),
            'Wed' => xl('Wed'),
            'Thu' => xl('Thu'),
            'Fri' => xl('Fri'),
            default => xl('Sat'),
        };
        return $day . ' ' . self::string(oeFormatShortDate($date->format('Y-m-d')));
    }

    /**
     * A Y-m-d date with its day of the week, in the user's language and date order.
     */
    private static function date(string $ymd): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
        return $date === false ? '' : dateformat($date->getTimestamp(), true);
    }

    /**
     * The event's start and end, or "All day".
     *
     * @param array<string, mixed> $event
     */
    private function time(array $event): string
    {
        $allDay = $event['alldayevent'] ?? null;
        if ($allDay === 1 || $allDay === '1') {
            return xl('All day');
        }
        $start = DateTimeImmutable::createFromFormat('!H:i:s', self::string($event['startTime'] ?? null));
        if ($start === false) {
            return '';
        }
        $format = $this->isTwelveHourFormat ? 'g:ia' : 'H:i';
        $seconds = self::int($event['duration'] ?? null);
        if ($seconds <= 0) {
            return $start->format($format);
        }
        return $start->format($format) . '–' . $start->modify('+' . $seconds . ' seconds')->format($format);
    }

    /**
     * @param array<string, mixed> $event
     */
    private function status(array $event): string
    {
        $code = self::string($event['apptstatus'] ?? null);
        if ($code === '' || $code === self::NO_STATUS) {
            return '';
        }
        return $this->statuses[$code]['title'] ?? $code;
    }

    /**
     * Born (date and age), phones and address.
     *
     * @param array<string, mixed> $event
     * @return array<string, string>
     */
    private static function patientFields(array $event): array
    {
        $dob = self::string($event['patient_dob'] ?? null);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob) === 1) {
            $dob = self::string(oeFormatShortDate($dob));
        }
        $ageRaw = $event['patient_age'] ?? null;
        $age = is_int($ageRaw) || is_string($ageRaw) ? trim((string) $ageRaw) : '';
        $born = $dob;
        if ($dob !== '' && $age !== '') {
            // Set apart from the date (two no-break spaces, as the box keeps runs of spaces short).
            $born = $dob . "\u{00A0}\u{00A0} (" . $age . ' ' . xl('years old') . ')';
        }

        return [
            'born' => $born,
            'address' => trim(self::string($event['patient_address'] ?? null), " ,"),
            'phoneCell' => self::string($event['hover_phone_cell'] ?? null),
            'phoneHome' => self::string($event['hover_phone_home'] ?? null),
        ];
    }

    /**
     * "Last, First" from the calendar's "Last, First Middle" patient name.
     *
     * @param array<string, mixed> $event
     */
    private static function patientName(array $event): string
    {
        return trim(self::string($event['patient_name'] ?? null), " ,");
    }

    /**
     * @param array<string, mixed> $event
     */
    private static function facility(array $event): string
    {
        $row = $event['facility_row'] ?? null;
        return is_array($row) ? self::string($row['name'] ?? null) : '';
    }

    /**
     * The appointment comment as plain text. The calendar keeps it prepared for HTML display
     * (tags it allows, characters escaped), and the box shows text, so both are undone here.
     *
     * @param array<string, mixed> $event
     */
    private static function comment(array $event): string
    {
        return self::text(self::string($event['hometext'] ?? null));
    }

    /**
     * Plain text from a value the calendar prepared for HTML display (pcVarPrepForDisplay or
     * pcVarPrepHTMLDisplay: tags it allows, characters escaped), for the box to set as text.
     */
    private static function text(string $prepared): string
    {
        return trim(html_entity_decode(strip_tags($prepared), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    private static function filled(array $fields): array
    {
        return array_filter($fields, static fn(string $value): bool => $value !== '');
    }

    private static function int(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }
        return 0;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
