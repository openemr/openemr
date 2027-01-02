<?php

/**
 * Adds to the calendar's events what their hover boxes show and the calendar's own query does
 * not load: the patient's phones, the Flow Board room and the follow-up interval. Two queries for the whole view, one by
 * appointment and one by patient, rather than one per event. An event the viewer may only see as
 * busy (busy_only) gets none of it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\PostCalendar\ViewModel;

use Closure;
use OpenEMR\Common\Database\QueryUtils;

final readonly class CalendarHoverDetails
{
    /** @var Closure(string, list<int>): list<array<mixed>> */
    private Closure $fetchRecords;

    /** @var Closure(string): string */
    private Closure $translate;

    /**
     * @param callable(string, list<int>): list<array<mixed>>|null $fetchRecords runs a query with its binds
     * @param callable(string): string|null                        $translate    turns a list title into the user's language
     * @param bool $withPatientDetails whether the user may see patients' demographics (patients/demo):
     *                                 without it, no phones are loaded and each event's date of
     *                                 birth, age and address are taken out, so neither the box nor
     *                                 the tooltip shows them
     * @param bool $withFollowupInterval whether the box shows appointments' follow-up intervals
     *                                   (gbl_appt_followup_interval): without it, none is loaded and
     *                                   each appointment is marked hover_followup_hidden, so the box
     *                                   neither shows the line nor offers to change it
     * @param bool $withBoxDetails whether the site shows the hover box (gbl_calendar_hover_box):
     *                             without it, nothing is queried, and patient details are still
     *                             taken out for a user who may not see them
     * @param bool $withReason whether the box shows appointments' reasons (gbl_appt_reason): only
     *                         then does each event get hover_reason, '' for none, and the box a line
     *                         for it
     */
    public function __construct(
        ?callable $fetchRecords = null,
        ?callable $translate = null,
        private bool $withPatientDetails = true,
        private bool $withFollowupInterval = true,
        private bool $withBoxDetails = true,
        private bool $withReason = false,
    ) {
        $this->fetchRecords = $fetchRecords === null
            ? static fn(string $sql, array $binds): array => QueryUtils::fetchRecords($sql, $binds)
            : $fetchRecords(...);
        $this->translate = $translate === null ? xl_list_label(...) : $translate(...);
    }

    /**
     * The same events, each with hover_room, hover_followup, hover_reason, hover_phone_cell and hover_phone_home where known,
     * and without patient details or follow-up intervals the box may not show (see the constructor).
     *
     * @param array<string, list<array<string, mixed>>> $eventsByDate the calendar's events by date
     * @return array<string, list<array<string, mixed>>>
     */
    public function attach(array $eventsByDate): array
    {
        $eventIds = [];
        $patientIds = [];
        foreach ($eventsByDate as $events) {
            foreach ($events as $event) {
                if (self::isBusyOnly($event)) {
                    continue;
                }
                $eventId = self::positiveInt($event['eid'] ?? null);
                if ($eventId !== null) {
                    $eventIds[$eventId] = $eventId;
                }
                $patientId = self::positiveInt($event['pid'] ?? null);
                if ($patientId !== null) {
                    $patientIds[$patientId] = $patientId;
                }
            }
        }
        if (!$this->withBoxDetails) {
            $eventIds = [];
            $patientIds = [];
        }
        if ($eventIds === [] && $this->withPatientDetails) {
            return $eventsByDate;
        }

        $appointments = $eventIds === [] ? [] : $this->appointments(array_values($eventIds));
        $phones = $patientIds === [] || !$this->withPatientDetails ? [] : $this->phones(array_values($patientIds));

        foreach ($eventsByDate as $date => $events) {
            foreach ($events as $index => $event) {
                if (!$this->withPatientDetails) {
                    unset($event['patient_dob'], $event['patient_age'], $event['patient_address']);
                }
                if (self::isBusyOnly($event)) {
                    $events[$index] = $event;
                    continue;
                }
                $eventId = self::positiveInt($event['eid'] ?? null);
                if ($eventId !== null) {
                    $appointment = $appointments[$eventId] ?? [];
                    if (isset($appointment['hover_room'])) {
                        $event['hover_room'] = $appointment['hover_room'];
                    }
                    // Read after the event was: only while it is still this patient's.
                    if (
                        isset($appointment['followup'])
                        && $appointment['followup']['pid'] === (self::positiveInt($event['pid'] ?? null) ?? 0)
                    ) {
                        $event['hover_followup'] = $appointment['followup']['text'];
                    }
                    if ($this->withReason) {
                        $reason = $appointment['reason'] ?? null;
                        // No line at all once the appointment is another patient's.
                        if ($reason === null || $reason['pid'] === (self::positiveInt($event['pid'] ?? null) ?? 0)) {
                            $event['hover_reason'] = $reason['text'] ?? '';
                        }
                    }
                    if (!$this->withFollowupInterval) {
                        $event['hover_followup_hidden'] = true;
                    }
                }
                $patientId = self::positiveInt($event['pid'] ?? null);
                if ($patientId !== null && isset($phones[$patientId])) {
                    $event['hover_phone_cell'] = $phones[$patientId]['cell'];
                    $event['hover_phone_home'] = $phones[$patientId]['home'];
                }
                $events[$index] = $event;
            }
            $eventsByDate[$date] = $events;
        }
        return $eventsByDate;
    }

    /**
     * The Flow Board room's title and the follow-up interval, by appointment; only those it has.
     * The follow-up comes with the patient it was read with.
     *
     * @param list<int> $eventIds
     * @return array<int, array{hover_room?: string, followup?: array{text: string, pid: int}, reason?: array{text: string, pid: int}}>
     */
    private function appointments(array $eventIds): array
    {
        $rows = ($this->fetchRecords)(
            'SELECT e.`pc_eid`, e.`pc_pid`, e.`pc_followup_interval`, e.`pc_reason`, lo.`title` FROM `openemr_postcalendar_events` AS e'
            . " LEFT JOIN `list_options` AS lo ON lo.`list_id` = 'patient_flow_board_rooms' AND lo.`option_id` = e.`pc_room` AND e.`pc_room` <> ''"
            . " WHERE (lo.`title` <> '' OR e.`pc_followup_interval` <> '' OR e.`pc_reason` <> '') AND e.`pc_eid` IN (" . self::placeholders($eventIds) . ')',
            $eventIds
        );
        $appointments = [];
        foreach ($rows as $row) {
            $eventId = self::positiveInt($row['pc_eid'] ?? null);
            if ($eventId === null) {
                continue;
            }
            $details = [];
            $title = $row['title'] ?? null;
            if (is_string($title) && $title !== '') {
                $details['hover_room'] = ($this->translate)($title);
            }
            $interval = $row['pc_followup_interval'] ?? null;
            if ($this->withFollowupInterval && is_string($interval) && $interval !== '') {
                $details['followup'] = [
                    'text' => $interval,
                    'pid' => self::positiveInt($row['pc_pid'] ?? null) ?? 0,
                ];
            }
            $reason = $row['pc_reason'] ?? null;
            if ($this->withReason && is_string($reason) && $reason !== '') {
                $details['reason'] = [
                    'text' => $reason,
                    'pid' => self::positiveInt($row['pc_pid'] ?? null) ?? 0,
                ];
            }
            $appointments[$eventId] = $details;
        }
        return $appointments;
    }

    /**
     * Cell and home phones by patient.
     *
     * @param list<int> $patientIds
     * @return array<int, array{cell: string, home: string}>
     */
    private function phones(array $patientIds): array
    {
        $rows = ($this->fetchRecords)(
            'SELECT `pid`, `phone_cell`, `phone_home` FROM `patient_data` WHERE `pid` IN ('
            . self::placeholders($patientIds) . ')',
            $patientIds
        );
        $phones = [];
        foreach ($rows as $row) {
            $patientId = self::positiveInt($row['pid'] ?? null);
            if ($patientId === null) {
                continue;
            }
            $cell = $row['phone_cell'] ?? null;
            $home = $row['phone_home'] ?? null;
            $phones[$patientId] = [
                'cell' => is_string($cell) ? trim($cell) : '',
                'home' => is_string($home) ? trim($home) : '',
            ];
        }
        return $phones;
    }

    /**
     * @param array<string, mixed> $event
     */
    private static function isBusyOnly(array $event): bool
    {
        return ($event['busy_only'] ?? false) === true;
    }

    /**
     * @param list<int> $ids
     */
    private static function placeholders(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $value = (int) $value;
        }
        return is_int($value) && $value > 0 ? $value : null;
    }
}
