<?php

/**
 * Adds to the calendar's events what their hover boxes show and the calendar's own query does
 * not load: the patient's phones, the Flow Board room and the appointment's confirmation. A few
 * queries for the whole view (by appointment, by patient, and the confirmation list) rather than
 * one per event. An event the viewer may only see as busy (busy_only) gets none of them.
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
use OpenEMR\Appointment\Confirmation\ConfirmationLabel;
use OpenEMR\Common\Database\QueryUtils;

final readonly class CalendarHoverDetails
{
    /** @var Closure(string, list<int|string>): list<array<mixed>> */
    private Closure $fetchRecords;

    /** @var Closure(string): string */
    private Closure $translate;

    /**
     * @param callable(string, list<int|string>): list<array<mixed>>|null $fetchRecords runs a query with its binds
     * @param callable(string): string|null                        $translate    turns a list title into the user's language
     * @param bool $withPatientDetails whether the user may see patients' demographics (patients/demo):
     *                                 without it, no phones are loaded and each event's date of
     *                                 birth, age and address are taken out, so neither the box nor
     *                                 the tooltip shows them
     * @param bool $withConfirmations  whether confirmations are recorded (gbl_appt_confirmation):
     *                                 without it no event gets one, so the box has no such line
     */
    public function __construct(
        ?callable $fetchRecords = null,
        ?callable $translate = null,
        private bool $withPatientDetails = true,
        private bool $withConfirmations = false,
    )
    {
        $this->fetchRecords = $fetchRecords === null
            ? static fn(string $sql, array $binds): array => QueryUtils::fetchRecords($sql, $binds)
            : $fetchRecords(...);
        $this->translate = $translate === null ? xl_list_label(...) : $translate(...);
    }

    /**
     * The same events, each with hover_room, hover_phone_cell and hover_phone_home where known,
     * and without patient details the user may not see (see the constructor). A patient's
     * appointment also gets hover_confirmation (the code, '' when not contacted yet) and
     * hover_confirmation_text (code and name) while confirmations are recorded and the list has
     * an option in use, or the appointment has one: the box then offers the line.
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
        if ($eventIds === [] && $this->withPatientDetails) {
            return $eventsByDate;
        }

        $rooms = $eventIds === [] ? [] : $this->rooms(array_values($eventIds));
        $confirming = $this->withConfirmations && $patientIds !== [];
        $confirmations = $confirming ? $this->confirmations(array_values($eventIds)) : [];
        // The list's options in use, by code: none means the practice doesn't track it.
        $choices = $confirming ? $this->confirmationChoices() : [];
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
                if ($eventId !== null && isset($rooms[$eventId])) {
                    $event['hover_room'] = $rooms[$eventId];
                }
                $patientId = self::positiveInt($event['pid'] ?? null);
                $confirmation = $eventId === null ? '' : ($confirmations[$eventId] ?? '');
                if ($confirming && $patientId !== null && ($choices !== [] || $confirmation !== '')) {
                    $event['hover_confirmation'] = $confirmation;
                    $event['hover_confirmation_text'] = $confirmation === ''
                        ? ''
                        : ConfirmationLabel::of($confirmation, $choices[$confirmation] ?? '');
                }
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
     * Room titles by appointment.
     *
     * @param list<int> $eventIds
     * @return array<int, string>
     */
    private function rooms(array $eventIds): array
    {
        $rows = ($this->fetchRecords)(
            'SELECT e.`pc_eid`, lo.`title` FROM `openemr_postcalendar_events` AS e'
            . " JOIN `list_options` AS lo ON lo.`list_id` = 'patient_flow_board_rooms' AND lo.`option_id` = e.`pc_room`"
            . " WHERE e.`pc_room` <> '' AND e.`pc_eid` IN (" . self::placeholders($eventIds) . ')',
            $eventIds
        );
        $rooms = [];
        foreach ($rows as $row) {
            $eventId = self::positiveInt($row['pc_eid'] ?? null);
            $title = $row['title'] ?? null;
            if ($eventId !== null && is_string($title) && $title !== '') {
                $rooms[$eventId] = ($this->translate)($title);
            }
        }
        return $rooms;
    }

    /**
     * Confirmation codes by appointment, for those that have one.
     *
     * @param list<int> $eventIds
     * @return array<int, string>
     */
    private function confirmations(array $eventIds): array
    {
        $rows = ($this->fetchRecords)(
            'SELECT `pc_eid`, `pc_confirmation` FROM `openemr_postcalendar_events`'
            . " WHERE `pc_confirmation` IS NOT NULL AND `pc_confirmation` <> '' AND `pc_eid` IN ("
            . self::placeholders($eventIds) . ')',
            $eventIds
        );
        $confirmations = [];
        foreach ($rows as $row) {
            $eventId = self::positiveInt($row['pc_eid'] ?? null);
            $code = $row['pc_confirmation'] ?? null;
            if ($eventId !== null && is_string($code) && $code !== '') {
                $confirmations[$eventId] = $code;
            }
        }
        return $confirmations;
    }

    /**
     * The confirmation list's options in use: translated titles by code.
     *
     * @return array<string, string>
     */
    private function confirmationChoices(): array
    {
        $rows = ($this->fetchRecords)(
            'SELECT `option_id`, `title` FROM `list_options` WHERE `list_id` = ? AND `activity` = 1',
            [ConfirmationLabel::LIST_ID]
        );
        $choices = [];
        foreach ($rows as $row) {
            $code = $row['option_id'] ?? null;
            $title = $row['title'] ?? null;
            if (is_string($code) && $code !== '') {
                $choices[$code] = is_string($title) ? ($this->translate)($title) : '';
            }
        }
        return $choices;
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
