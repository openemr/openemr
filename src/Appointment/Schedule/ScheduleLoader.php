<?php

/**
 * Reads a schedule: the appointments of some providers from one date to another, with their
 * Visit Lists in order, the patients' details and each patient's next appointment.
 *
 * Appointments come from the calendar's own fetchEvents(), so repeating appointments,
 * excluded dates and dates edited on their own appear as the calendar shows them. Like the
 * calendar, only active events (pc_eventstatus = 1) are read. Patients and next appointments
 * are read in one query each, never one per row.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Schedule;

use Closure;
use DateInterval;
use DateTimeImmutable;
use DomainException;
use OpenEMR\Appointment\Arrival\ArrivalStatuses;
use OpenEMR\Appointment\VisitList\VisitList;
use OpenEMR\Appointment\VisitList\VisitListSchedule;
use OpenEMR\Appointment\VisitList\VisitListService;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\PostCalendar\ViewModel\VisitListDayColumn;

final readonly class ScheduleLoader
{
    /** @var Closure(string, string, string, list<int|string>, int): list<array<mixed>> */
    private Closure $fetchEvents;

    /** @var Closure(string, list<int|string>): list<array<mixed>> */
    private Closure $fetchRecords;

    /** @var Closure(string): string */
    private Closure $translateList;

    /** @var Closure(string): string */
    private Closure $translateCategory;

    /**
     * @param callable(string, string, string, list<int|string>, int): list<array<mixed>>|null $fetchEvents
     *        fetchEvents() from one date to another (Y-m-d) with an extra WHERE clause and its binds; the last
     *        argument is its nextX (1: from the first date on, only the first date of each repeating event)
     * @param callable(string, list<int|string>): list<array<mixed>>|null $fetchRecords runs a query with binds
     * @param callable(string): string|null $translateList     a list option title as the user reads it
     * @param callable(string): string|null $translateCategory a calendar category name as the user reads it
     * @param ?int $facilityUserId the user whose facilities limit which providers are shown, as the
     *        calendar limits its provider list (restrict_user_facility on and the user not an
     *        authorized provider); null when every provider with a calendar is shown
     */
    public function __construct(
        private VisitListService $visitLists = new VisitListService(),
        private ScheduleAssembler $assembler = new ScheduleAssembler(),
        ?callable $fetchEvents = null,
        ?callable $fetchRecords = null,
        ?callable $translateList = null,
        ?callable $translateCategory = null,
        private ?int $facilityUserId = null,
    ) {
        $this->fetchEvents = Closure::fromCallable($fetchEvents ?? self::calendarEvents(...));
        $this->fetchRecords = Closure::fromCallable($fetchRecords ?? QueryUtils::fetchRecords(...));
        $this->translateList = Closure::fromCallable($translateList ?? xl_list_label(...));
        $this->translateCategory = Closure::fromCallable(
            $translateCategory ?? xl_appt_category(...)
        );
    }

    /**
     * The names of those providers the calendar would offer this user, by ID, in the order asked
     * for: each has a calendar (active, authorized, Calendar checked in Users), and when the
     * user's facilities limit the calendar, works at one of them (as UserService's calendar list
     * decides it: the provider's default facility, or one added in Users). A user with no
     * facilities of their own in Users isn't limited, as getUserFacilities() decides it. Any
     * other provider is left out, so the schedule answers as for an unknown one.
     *
     * @param list<int> $providerIds
     * @return array<int, string>
     */
    public function providers(array $providerIds): array
    {
        $providerIds = self::ids($providerIds);
        if ($providerIds === []) {
            return [];
        }
        if ($this->facilityUserId === null) {
            $rows = ($this->fetchRecords)(
                self::inList(<<<'SQL'
                    SELECT
                        `id`,
                        `fname`,
                        `lname`
                    FROM `users`
                    WHERE
                        `active` = 1 AND `authorized` = 1 AND `calendar` = 1
                        AND `id` IN (?)
                    SQL, $providerIds),
                $providerIds
            );
        } else {
            $rows = ($this->fetchRecords)(
                self::inList(<<<'SQL'
                    SELECT
                        `p`.`id`,
                        `p`.`fname`,
                        `p`.`lname`
                    FROM `users` AS `p`
                    WHERE
                        `p`.`active` = 1 AND `p`.`authorized` = 1 AND `p`.`calendar` = 1
                        AND `p`.`id` IN (?)
                        AND (
                            NOT EXISTS (
                                SELECT 1
                                FROM `users_facility` AS `own`
                                WHERE `own`.`tablename` = 'users' AND `own`.`table_id` = ?
                            )
                            OR EXISTS (
                                SELECT 1
                                FROM `facility` AS `f`
                                INNER JOIN `users` AS `me` ON `me`.`id` = ?
                                WHERE
                                    (
                                        `f`.`id` = `me`.`facility_id`
                                        OR `f`.`id` IN (
                                            SELECT `mine`.`facility_id`
                                            FROM `users_facility` AS `mine`
                                            WHERE
                                                `mine`.`tablename` = 'users'
                                                AND `mine`.`table_id` = `me`.`id`
                                        )
                                    )
                                    AND (
                                        `f`.`id` = `p`.`facility_id`
                                        OR `f`.`id` IN (
                                            SELECT `theirs`.`facility_id`
                                            FROM `users_facility` AS `theirs`
                                            WHERE
                                                `theirs`.`tablename` = 'users'
                                                AND `theirs`.`table_id` = `p`.`id`
                                        )
                                    )
                            )
                        )
                    SQL, $providerIds),
                [...$providerIds, $this->facilityUserId, $this->facilityUserId]
            );
        }
        $names = [];
        foreach ($rows as $row) {
            $id = self::positiveInt($row['id'] ?? null);
            if ($id !== null) {
                $names[$id] = trim(self::string($row['fname'] ?? null) . ' ' . self::string($row['lname'] ?? null));
            }
        }
        $ordered = [];
        foreach ($providerIds as $id) {
            if (isset($names[$id])) {
                $ordered[$id] = $names[$id];
            }
        }
        return $ordered;
    }

    /**
     * Every provider the calendar would offer this user, by ID, by last name then first name:
     * the choices of a schedule window's provider list.
     *
     * @return array<int, string>
     */
    public function calendarProviders(): array
    {
        $rows = ($this->fetchRecords)(
            <<<'SQL'
                SELECT `id`
                FROM `users`
                WHERE `active` = 1 AND `authorized` = 1 AND `calendar` = 1
                ORDER BY `lname`, `fname`, `id`
                SQL,
            []
        );
        $ids = [];
        foreach ($rows as $row) {
            $id = self::positiveInt($row['id'] ?? null);
            if ($id !== null) {
                $ids[] = $id;
            }
        }
        return $this->providers($ids);
    }

    /**
     * @param array<int, string> $providers names by ID, as providers() returns them
     * @param bool $withPatientDetails whether to read each patient's date of birth, address and
     *        phones, and to show appointment comments (the user may read demographics)
     * @param bool $withNextAppointments whether to find each patient's next appointment after
     *        the range (a range of more than one day leaves it out: an appointment early in the
     *        range would show one after the range, not its own next one)
     */
    public function load(
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        array $providers,
        bool $withPatientDetails,
        bool $withNextAppointments = true,
    ): ScheduleDataset {
        $fromYmd = $from->format('Y-m-d');
        $toYmd = $to->format('Y-m-d');
        if ($toYmd < $fromYmd) {
            throw new DomainException('Schedule date range cannot end before it starts');
        }
        $providerIds = array_keys($providers);
        if ($providerIds === []) {
            return new ScheduleDataset($from, $to, []);
        }

        // A user the calendar limits to their facilities sees only appointments at those, as the
        // calendar shows only the facility picked from them.
        $facilityIds = $this->visibleFacilities();
        if ($facilityIds === []) {
            return new ScheduleDataset($from, $to, []);
        }
        $where = ' AND e.pc_eventstatus = 1 AND e.pc_aid IN (' . self::placeholders($providerIds) . ')';
        $binds = array_map(strval(...), $providerIds);
        if ($facilityIds !== null) {
            $where .= ' AND e.pc_facility IN (' . self::placeholders($facilityIds) . ')';
            $binds = [...$binds, ...array_map(strval(...), $facilityIds)];
        }
        $events = ($this->fetchEvents)($fromYmd, $toYmd, $where, $binds, 0);
        $patientIds = [];
        foreach ($events as $event) {
            $pid = self::positiveInt($event['pid'] ?? null);
            if ($pid !== null) {
                $patientIds[$pid] = $pid;
            }
        }
        $patientIds = array_values($patientIds);

        return $this->assembler->assemble(
            $from,
            $to,
            $providers,
            $events,
            self::atFacilities($this->visitLists->forDates($from, $to, $providerIds), $facilityIds),
            $this->patients($patientIds, $from, $withPatientDetails),
            $withNextAppointments ? $this->nextAppointments($patientIds, $to) : [],
            $this->statuses(),
            $this->translateCategory,
            $withPatientDetails,
        );
    }

    /**
     * The facilities whose appointments the user may see, or null when they aren't limited: no
     * facility user, or one with no facilities of their own in Users (getUserFacilities()'s rule).
     * Otherwise their default facility and those added in Users.
     *
     * @return ?list<int>
     */
    private function visibleFacilities(): ?array
    {
        if ($this->facilityUserId === null) {
            return null;
        }
        $rows = ($this->fetchRecords)(
            <<<'SQL'
            SELECT `mine`.`facility_id`
            FROM `users_facility` AS `mine`
            WHERE `mine`.`tablename` = 'users' AND `mine`.`table_id` = ?
            UNION
            SELECT `me`.`facility_id`
            FROM `users` AS `me`
            WHERE
                `me`.`id` = ?
                AND EXISTS (
                    SELECT 1
                    FROM `users_facility` AS `own`
                    WHERE `own`.`tablename` = 'users' AND `own`.`table_id` = `me`.`id`
                )
            SQL,
            [$this->facilityUserId, $this->facilityUserId]
        );
        if ($rows === []) {
            return null;
        }
        $ids = [];
        foreach ($rows as $row) {
            $id = self::positiveInt($row['facility_id'] ?? null);
            if ($id !== null) {
                $ids[$id] = $id;
            }
        }
        return array_values($ids);
    }

    /**
     * Only the Visit Lists whose block is at one of the facilities (all of them when null).
     *
     * @param ?list<int> $facilityIds
     */
    private static function atFacilities(VisitListSchedule $schedule, ?array $facilityIds): VisitListSchedule
    {
        if ($facilityIds === null) {
            return $schedule;
        }
        return new VisitListSchedule(
            array_values(array_filter(
                $schedule->lists,
                static fn(VisitList $list): bool => in_array($list->block->facilityId, $facilityIds, true)
            )),
            $schedule->unplaced,
        );
    }

    /**
     * @param list<int> $patientIds
     * @return array<int, SchedulePatient> by pid
     */
    private function patients(array $patientIds, DateTimeImmutable $onDate, bool $withDetails): array
    {
        if ($patientIds === []) {
            return [];
        }
        $rows = ($this->fetchRecords)(
            self::inList(<<<'SQL'
                SELECT
                    `pid`,
                    `pubpid`,
                    `fname`,
                    `mname`,
                    `lname`,
                    `DOB`,
                    `street`,
                    `street_line_2`,
                    `city`,
                    `state`,
                    `postal_code`,
                    `phone_home`,
                    `phone_cell`,
                    `phone_biz`,
                    `ss`
                FROM `patient_data`
                WHERE `pid` IN (?)
                SQL, $patientIds),
            $patientIds
        );
        $insurance = $withDetails ? $this->primaryInsurance($patientIds, $onDate) : [];
        $patients = [];
        foreach ($rows as $row) {
            $pid = self::positiveInt($row['pid'] ?? null);
            if ($pid === null) {
                continue;
            }
            $patients[$pid] = new SchedulePatient(
                $pid,
                self::string($row['pubpid'] ?? null),
                self::string($row['lname'] ?? null),
                self::string($row['fname'] ?? null),
                self::string($row['mname'] ?? null),
                $withDetails ? self::details($row, $onDate, $insurance[$pid] ?? ['name' => '', 'id' => '']) : null,
            );
        }
        return $patients;
    }

    /**
     * Each patient's primary insurance in effect on the date: the company's name and the policy
     * number. Where more than one policy is in effect, the one that started last.
     *
     * @param list<int> $patientIds
     * @return array<int, array{name: string, id: string}> by pid
     */
    private function primaryInsurance(array $patientIds, DateTimeImmutable $onDate): array
    {
        $date = $onDate->format('Y-m-d');
        $rows = ($this->fetchRecords)(
            self::inList(<<<'SQL'
                SELECT
                    `i`.`pid`,
                    `i`.`date`,
                    `i`.`policy_number`,
                    `c`.`name`
                FROM `insurance_data` AS `i`
                LEFT JOIN `insurance_companies` AS `c` ON `i`.`provider` = `c`.`id`
                WHERE
                    `i`.`type` = 'primary'
                    AND `i`.`pid` IN (?)
                    AND (`i`.`date` IS NULL OR `i`.`date` <= ?)
                    AND (`i`.`date_end` IS NULL OR `i`.`date_end` >= ?)
                ORDER BY `i`.`pid`, `i`.`date`
                SQL, $patientIds),
            [...$patientIds, $date, $date]
        );
        $insurance = [];
        foreach ($rows as $row) {
            $pid = self::positiveInt($row['pid'] ?? null);
            if ($pid !== null) {
                // Ordered by date, so the last one read started last.
                $insurance[$pid] = ['name' => self::string($row['name'] ?? null), 'id' => self::string($row['policy_number'] ?? null)];
            }
        }
        return $insurance;
    }

    /**
     * @param array<mixed> $row
     * @param array{name: string, id: string} $insurance
     */
    private static function details(array $row, DateTimeImmutable $onDate, array $insurance): SchedulePatientDetails
    {
        $dobText = self::string($row['DOB'] ?? null);
        $dob = DateTimeImmutable::createFromFormat('!Y-m-d', $dobText);
        if ($dob === false || $dob->format('Y-m-d') !== $dobText) {
            $dob = null;
        }
        return new SchedulePatientDetails(
            $dob,
            $dob === null || $dob > $onDate ? null : $dob->diff($onDate)->y,
            self::string($row['street'] ?? null),
            self::string($row['street_line_2'] ?? null),
            self::string($row['city'] ?? null),
            self::string($row['state'] ?? null),
            self::string($row['postal_code'] ?? null),
            self::string($row['phone_home'] ?? null),
            self::string($row['phone_cell'] ?? null),
            self::string($row['phone_biz'] ?? null),
            self::string($row['ss'] ?? null),
            $insurance['name'],
            $insurance['id'],
        );
    }

    /**
     * Each patient's first appointment after the given date, with any provider, repeating
     * appointments included. Canceled and no-show appointments don't count.
     *
     * @param list<int> $patientIds
     * @return array<int, ScheduleNextAppointment> by pid
     */
    private function nextAppointments(array $patientIds, DateTimeImmutable $after): array
    {
        if ($patientIds === []) {
            return [];
        }
        $from = $after->add(new DateInterval('P1D'))->format('Y-m-d');
        $skipped = ArrivalStatuses::NOT_SEEN;
        $events = ($this->fetchEvents)(
            $from,
            $from,
            ' AND e.pc_eventstatus = 1 AND e.pc_pid IN (' . self::placeholders($patientIds) . ')'
            . ' AND e.pc_apptstatus NOT IN (' . self::placeholders($skipped) . ')',
            [...array_map(strval(...), $patientIds), ...$skipped],
            1
        );

        $next = [];
        foreach ($events as $event) {
            $pid = self::positiveInt($event['pid'] ?? null);
            $start = DateTimeImmutable::createFromFormat(
                '!Y-m-d H:i:s',
                self::string($event['pc_eventDate'] ?? null) . ' ' . self::string($event['pc_startTime'] ?? null)
            );
            if ($pid === null || $start === false || $start->format('Y-m-d') < $from) {
                continue;
            }
            if (isset($next[$pid]) && $next[$pid]->start <= $start) {
                continue;
            }
            $next[$pid] = new ScheduleNextAppointment(
                $start,
                trim(self::string($event['ufname'] ?? null) . ' ' . self::string($event['ulname'] ?? null))
            );
        }
        return $next;
    }

    /**
     * @return array<string, array{title: string, color: string}>
     */
    private function statuses(): array
    {
        return VisitListDayColumn::appointmentStatuses(
            ($this->fetchRecords)(
                "SELECT `option_id`, `title`, `notes` FROM `list_options` WHERE `list_id` = 'apptstat' AND `activity` = 1",
                []
            ),
            $this->translateList
        );
    }

    /**
     * @param list<int|string> $binds
     * @return list<array<mixed>>
     */
    private static function calendarEvents(string $from, string $to, string $where, array $binds, int $nextX): array
    {
        require_once OEGlobalsBag::getInstance()->getSrcDir() . '/appointments.inc.php';
        return array_values(array_filter(fetchEvents($from, $to, $where, null, false, $nextX, $binds), is_array(...)));
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
    }

    /**
     * The query with its one `IN (?)` widened to a placeholder for each value, so the query can
     * be written whole (and linted) with a list of any length.
     *
     * @param list<mixed> $values at least one
     */
    private static function inList(string $sql, array $values): string
    {
        if ($values === [] || substr_count($sql, 'IN (?)') !== 1) {
            throw new \LogicException('A list query needs one IN (?) and at least one value');
        }
        return str_replace('IN (?)', 'IN (' . self::placeholders($values) . ')', $sql);
    }

    /**
     * @param list<mixed> $values
     */
    private static function placeholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value) || !ctype_digit($value)) {
            return null;
        }
        $number = (int) $value;
        return $number > 0 ? $number : null;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
