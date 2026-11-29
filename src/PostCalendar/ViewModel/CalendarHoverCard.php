<?php

/**
 * CalendarHoverCard
 *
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
use OpenEMR\Appointment\VisitList\VisitListEntry;

/**
 * @phpstan-import-type AppointmentStatus from VisitListDayColumn
 * @phpstan-type HoverCardData array{
 *     kind: 'patient'|'group'|'event'|'block',
 *     heading: string,
 *     pid: int,
 *     gid: int,
 *     fields: array<string, string>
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
     * @param array<string, mixed> $event the event as the calendar loads it
     * @return HoverCardData
     */
    public function forEvent(array $event): array
    {
        $catid = self::int($event['catid'] ?? null);
        $pid = self::int($event['pid'] ?? null);
        $gid = self::int($event['gid'] ?? null);
        $category = self::string($event['catname'] ?? null);

        $fields = [
            'date' => $this->date($event),
            'time' => $this->time($event),
            'provider' => self::string($event['provider_name'] ?? null),
            'facility' => self::facility($event),
        ];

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
            $title = self::string($event['title'] ?? null);
            $heading = in_array($catid, self::TITLED_CATEGORIES, true) && $title !== '' ? $title : $category;
        }

        $fields['comment'] = self::comment($event);
        $fields['repeats'] = self::int($event['recurrtype'] ?? null) > 0 ? xl('Repeating appointment') : '';

        return [
            'kind' => $kind,
            'heading' => $heading,
            'pid' => $kind === 'patient' ? $pid : 0,
            'gid' => $kind === 'group' ? $gid : 0,
            'fields' => self::filled($fields),
        ];
    }

    /**
     * The card of a patient on a Visit List: the list and the patient's place on it in place of
     * a time, since the patient has none of their own.
     *
     * @param array<string, mixed> $event     the patient's appointment as the calendar loads it
     * @param string               $listLabel the list's title and time range
     * @return HoverCardData
     */
    public function forVisitListPatient(array $event, VisitListEntry $entry, string $listLabel): array
    {
        $fields = [
            'visitList' => $listLabel,
            'order' => $entry->sequence === null ? '' : (string) $entry->sequence,
            'stop' => $entry->stop === null ? '' : (string) $entry->stop,
            'date' => $this->date($event),
            'provider' => self::string($event['provider_name'] ?? null),
            'facility' => self::facility($event),
            'category' => self::string($event['catname'] ?? null),
            'status' => $this->status($event),
            'room' => self::string($event['hover_room'] ?? null),
        ];
        $fields += self::patientFields($event);
        $fields['comment'] = self::comment($event);

        return [
            'kind' => 'patient',
            'heading' => self::patientName($event),
            'pid' => $entry->patientId,
            'gid' => 0,
            'fields' => self::filled($fields),
        ];
    }

    /**
     * The card of a Visit List block's header.
     *
     * @param array<string, mixed> $event     the block as the calendar loads it
     * @param string               $title     the list's title
     * @param string               $timeLabel the block's time range
     * @param int                  $count     the patients shown on the list
     * @return HoverCardData
     */
    public function forVisitListBlock(array $event, string $title, string $timeLabel, int $count): array
    {
        $fields = [
            'date' => $this->date($event),
            'time' => $timeLabel,
            'provider' => self::string($event['provider_name'] ?? null),
            'facility' => self::facility($event),
            'patients' => (string) $count,
            'comment' => self::comment($event),
            'repeats' => self::int($event['recurrtype'] ?? null) > 0 ? xl('Repeating appointment') : '',
        ];

        return [
            'kind' => 'block',
            'heading' => $title,
            'pid' => 0,
            'gid' => 0,
            'fields' => self::filled($fields),
        ];
    }

    /**
     * @param array<string, mixed> $event
     */
    private function date(array $event): string
    {
        $prefix = self::string($event['tooltip_date_prefix'] ?? null);
        if ($prefix !== '') {
            return $prefix;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', self::string($event['eventDate'] ?? null));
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
            $born = $dob . ' (' . $age . ')';
        }

        return [
            'born' => $born,
            'phoneCell' => self::string($event['hover_phone_cell'] ?? null),
            'phoneHome' => self::string($event['hover_phone_home'] ?? null),
            'address' => trim(self::string($event['patient_address'] ?? null), " ,"),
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
        $comment = self::string($event['hometext'] ?? null);
        return trim(html_entity_decode(strip_tags($comment), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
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
