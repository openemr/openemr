<?php

/**
 * VisitListService
 *
 * Finds the Visit Lists for some providers over a range of dates: each Visit List block
 * occurrence, and the Visit List patients (pc_visit_list = 1) that belong on it. Blocks are
 * found by the category's constant ID (visit_list), never its pc_catid, which differs from
 * site to site. A repeating block's dates are worked out the way the calendar works them
 * out (fetchEvents() in appointments.inc.php), so excluded dates are left out. Like the
 * calendar, only active events (pc_eventstatus = 1) are read.
 *
 * Database access and the series expansion are injected, so the lookups are unit-testable
 * without a database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\VisitList;

use Closure;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Lcobucci\Clock\SystemClock;
use OpenEMR\Appointment\FlowBoard\TrackerTime;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use Psr\Clock\ClockInterface;

final readonly class VisitListService
{
    /** pc_constant_id of the Visit List category. */
    public const CATEGORY_CONSTANT_ID = 'visit_list';

    /**
     * Narrows an update of a patient to the row as it was recorded before the save: still on a
     * Visit List, with the same provider, date and start.
     */
    private const STILL_THERE = ' AND `pc_visit_list` = 1 AND `pc_aid` = ? AND `pc_eventDate` = ? AND `pc_startTime` = ?';

    /** @var Closure(string, array<int, string|int>): list<array<mixed>> */
    private Closure $fetchRecords;

    /** @var Closure(string, string, string, array<int, string|int>, bool): list<array<mixed>> */
    private Closure $fetchEvents;

    /** @var Closure(string, array<int, int|string|null>): int */
    private Closure $execute;

    /** @var Closure(array<mixed>, string, string): list<string> */
    private Closure $repeatPattern;

    private TrackerTime $trackerTime;

    /**
     * @param callable(string, array<int, string|int>): list<array<mixed>>|null $fetchRecords
     * @param callable(string, string, string, array<int, string|int>, bool): list<array<mixed>>|null $fetchEvents
     *        events from one date to another (Y-m-d) with repeating ones expanded to each date,
     *        given an extra WHERE clause and its binds, as fetchEvents() returns them; the last
     *        argument asks for a locking read (see lockedEntries())
     * @param callable(string, array<int, int|string|null>): int|null $execute runs a statement that changes rows
     *        and returns how many rows it changed
     * @param callable(array<mixed>, string, string): list<string>|null $repeatPattern the dates (Y-m-d) an event
     *        row repeats on from one date to another, ignoring its excluded dates
     */
    public function __construct(
        ?callable $fetchRecords = null,
        ?callable $fetchEvents = null,
        private VisitListMatcher $matcher = new VisitListMatcher(),
        ?callable $execute = null,
        ?callable $repeatPattern = null,
        private ClockInterface $clock = new SystemClock(new DateTimeZone('UTC')),
    ) {
        $this->fetchRecords = Closure::fromCallable($fetchRecords ?? QueryUtils::fetchRecords(...));
        $this->fetchEvents = Closure::fromCallable($fetchEvents ?? self::fetchCalendarEvents(...));
        $this->execute = Closure::fromCallable($execute ?? static function (string $sql, array $binds): int {
            QueryUtils::sqlStatementThrowException($sql, $binds);
            $changed = QueryUtils::affectedRows();
            return is_int($changed) ? $changed : 0;
        });
        $this->repeatPattern = Closure::fromCallable($repeatPattern ?? self::calendarRepeatPattern(...));
        $this->trackerTime = new TrackerTime($this->execute);
    }

    /**
     * The Visit Lists of the given providers from one date to another, both included.
     *
     * @param list<int> $providerIds
     */
    public function forDates(DateTimeImmutable $from, DateTimeImmutable $to, array $providerIds): VisitListSchedule
    {
        $fromDate = $from->format('Y-m-d');
        $toDate = $to->format('Y-m-d');
        if ($toDate < $fromDate) {
            throw new DomainException('Visit List date range cannot end before it starts');
        }

        $providerIds = array_values(array_unique($providerIds));
        if ($providerIds === []) {
            return VisitListSchedule::empty();
        }
        foreach ($providerIds as $providerId) {
            if ($providerId <= 0) {
                throw new DomainException('Visit List provider ID must be positive');
            }
        }

        return $this->matcher->match(
            $this->blocks($fromDate, $toDate, $providerIds),
            $this->entries($fromDate, $toDate, $providerIds)
        );
    }

    /**
     * The Order # a patient added to the Visit List of this provider at this time gets: one
     * past the highest on that list, or 1 when the list is empty or there is no such block.
     */
    public function nextSequence(int $providerId, DateTimeImmutable $start): int
    {
        $claiming = self::claimingList($this->forDates($start, $start, [$providerId]), $providerId, $start);
        if ($claiming === null) {
            return 1;
        }

        $highest = 0;
        foreach ($claiming->entries as $entry) {
            $highest = max($highest, $entry->sequence ?? 0);
        }
        return $highest + 1;
    }

    /**
     * An appointment's copies as they are now, read before the editor saves it so that
     * place() can find them and keep each one's start time afterwards.
     */
    public function copiesBefore(int $eventId): VisitListCopies
    {
        if ($eventId <= 0) {
            throw new DomainException('Visit List patient event ID must be positive');
        }

        $multiple = null;
        $startByProvider = [];
        $lists = [];
        foreach ($this->copyRows($eventId, null) as $row) {
            $multiple ??= self::positiveInt($row['pc_multiple'] ?? null);
            $copyId = self::positiveInt($row['pc_eid'] ?? null);
            $providerId = self::positiveInt($row['pc_aid'] ?? null);
            $start = self::startOf($row);
            if ($providerId === null || $start === null) {
                continue;
            }
            $startByProvider[$providerId] = $start;
            $list = $copyId === null ? null : $this->forDates($start, $start, [$providerId])->listFor($copyId);
            if ($list !== null) {
                $lists[self::listKey($list)] = $list;
            }
        }
        return new VisitListCopies($multiple, $startByProvider, array_values($lists));
    }

    /**
     * Mark an appointment as a Visit List patient with its Order # and Stop #, along with the
     * copies of it for other providers (a multi-provider appointment shares pc_multiple). A
     * Visit List patient has no time of its own, so each loses any duration.
     *
     * Pass the copies as they were before the save ($before) when the editor saved an existing
     * appointment. The copies are then found by their group even when the editor deleted the
     * copy it opened, and a copy whose provider and date are unchanged keeps its own start time
     * rather than the one the editor wrote to every copy.
     *
     * Each copy's provider and date decide the list it belongs on. When no Visit List block of
     * that provider claims its start time on that date (its date or provider was changed), it
     * moves to the start of the provider's first block that day. With no block that day it
     * keeps its time.
     *
     * Each list a copy lands on is then renumbered with that copy at place $sequence (last when
     * null), moving the others down; each list a copy left ($before) is renumbered to close the
     * gap.
     *
     * Run it inside a transaction: those lists are locked (lockLists()) before anything is
     * written, so two saves on one list can't leave it with duplicate numbers.
     */
    public function place(int $eventId, ?int $sequence, ?int $stop, ?VisitListCopies $before = null): void
    {
        if ($eventId <= 0) {
            throw new DomainException('Visit List patient event ID must be positive');
        }
        if ($sequence !== null && $sequence <= 0) {
            throw new DomainException('Visit List order must be positive');
        }
        if ($stop !== null && $stop <= 0) {
            throw new DomainException('Visit List stop must be positive');
        }

        // The lists the copies land on and the lists they left, held before anything is written.
        $lists = self::copyLists($this->copyRows($eventId, $before?->multiple));
        foreach ($before->lists ?? [] as $left) {
            $lists[] = [$left->block->providerId, $left->block->start->format('Y-m-d')];
        }
        $this->lockLists($lists);
        // The copies again, now held: the first read was not locked, so another save may have
        // moved one since. A copy now on a list not yet held has that list held too.
        $copyRows = $this->copyRows($eventId, $before?->multiple, true);
        $moved = array_udiff(self::copyLists($copyRows), $lists, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        if ($moved !== []) {
            $this->lockLists(array_values($moved));
        }

        $copyIds = [];
        foreach ($copyRows as $row) {
            $copyId = self::positiveInt($row['pc_eid'] ?? null);
            if ($copyId === null) {
                continue;
            }
            $start = self::startOf($row);
            $providerId = self::positiveInt($row['pc_aid'] ?? null);
            $startTime = null;
            $readStart = $start;
            $where = '';
            $whereBinds = [];
            if ($start !== null && $providerId !== null) {
                // Only where it was read, held, from: its provider and date pick its list.
                $where = ' AND `pc_aid` = ? AND `pc_eventDate` = ?';
                $whereBinds = [(string) $providerId, $start->format('Y-m-d')];
                $start = $before?->startOn($providerId, $start) ?? $start;
                $startTime = $this->startOnABlock($providerId, $start)->format('H:i:s');
            }

            ($this->execute)(
                'UPDATE `openemr_postcalendar_events` SET `pc_visit_list` = 1, `pc_visit_seq` = ?, `pc_visit_stop` = ?,'
                . ' `pc_startTime` = COALESCE(?, `pc_startTime`), `pc_endTime` = `pc_startTime`,'
                . ' `pc_duration` = 0, `pc_alldayevent` = 0 WHERE `pc_eid` = ?' . $where,
                [$sequence, $stop, $startTime, $copyId, ...$whereBinds]
            );
            if ($readStart !== null && $startTime !== null) {
                $this->trackerTime->move($copyId, $readStart->format('Y-m-d'), $readStart->format('H:i:s'), $startTime);
            }
            $copyIds[] = $copyId;
        }

        // The lists as they are now, read locked like the rest of this save: a plain read may
        // see them as they were before another save moved a block.
        $renumbered = [];
        foreach ($copyIds as $copyId) {
            $list = $this->lockedListOf($copyId);
            if ($list !== null) {
                $this->renumber($list, $copyId, $sequence);
                $renumbered[self::listKey($list)] = true;
            }
        }
        foreach ($before->lists ?? [] as $left) {
            // renumber() finds the list's patients now; a block that is gone has none.
            if (!isset($renumbered[self::listKey($left)])) {
                $this->renumber($left);
            }
        }
    }

    /**
     * After a patient was taken off its Visit List: renumber each list its copies were on
     * ($before, read before the change), as it is now, to close the gap.
     */
    public function closeGaps(VisitListCopies $before): void
    {
        foreach ($before->lists as $left) {
            $list = $this->current($left);
            if ($list !== null) {
                $this->renumber($list);
            }
        }
    }

    /**
     * The list a Visit List patient is on now, as listOf(), from locked reads of the patient,
     * its provider's blocks and Visit List patients that day: for a save that holds them.
     */
    private function lockedListOf(int $eventId): ?VisitList
    {
        $rows = ($this->fetchRecords)(
            'SELECT `pc_aid`, `pc_eventDate`, `pc_startTime` FROM `openemr_postcalendar_events`'
            . ' WHERE `pc_eid` = ? AND `pc_visit_list` = 1 AND `pc_eventstatus` = 1 FOR UPDATE',
            [$eventId]
        );
        $row = $rows[0] ?? null;
        $providerId = self::positiveInt($row['pc_aid'] ?? null);
        $start = $row === null ? null : self::startOf($row);
        if ($providerId === null || $start === null) {
            return null;
        }
        $date = $start->format('Y-m-d');
        return $this->matcher->match(
            $this->blocks($date, $date, [$providerId], true),
            $this->entries($date, $date, [$providerId], true)
        )->listFor($eventId);
    }

    /**
     * Number a list's patients 1 to n in list order, with one patient put at a place (last
     * when the place is null or past the end) and the others moved down to make room. Only the
     * Order # of patients whose number changes is written; Stop # is never changed. The list's patients are those on it now,
     * not those it was read with: a patient that has left it since is not written, and one
     * that has joined it is numbered too.
     */
    public function renumber(VisitList $list, ?int $movingEventId = null, ?int $position = null): void
    {
        $this->write($this->lockedEntries($list), $movingEventId, $position);
    }

    /**
     * Number the patients the list was read with, by the Order # and Stop # stored now (read
     * locked), for a list whose block has moved since it was read: the block no longer claims
     * them where they are, so they are not found on it now. A patient that has left the list
     * since is left out, so the others close its place.
     */
    private function renumberAsRead(VisitList $list): void
    {
        $this->write($this->lockedAsRead($list->entries), null, null);
    }

    /**
     * Write the Order # of each patient whose number changes.
     *
     * @param list<VisitListEntry> $entries in list order
     */
    private function write(array $entries, ?int $movingEventId, ?int $position): void
    {
        $numbers = VisitListOrder::place($entries, $movingEventId, $position);
        foreach ($entries as $entry) {
            $number = $numbers[$entry->eventId] ?? null;
            if ($number === null || $number === $entry->sequence) {
                continue;
            }
            ($this->execute)(
                'UPDATE `openemr_postcalendar_events` SET `pc_visit_seq` = ? WHERE `pc_eid` = ?' . self::STILL_THERE,
                [$number, $entry->eventId, ...self::stillThereBinds($entry)]
            );
        }
    }

    /**
     * Hold every Visit List patient of these providers on these dates, one provider and date
     * at a time in a fixed order (provider, then date; each in pc_eid order), so saves that
     * renumber the same lists wait for each other instead of renumbering from numbers another
     * save is changing. Call it inside a transaction, before writing any of those patients:
     * locks taken in one order by every save cannot deadlock each other.
     *
     * A save that changes a block passes $blocksForUpdate: it holds the lists' blocks for
     * update rather than shared, before its own block's row, so two block saves on one
     * provider's day take their blocks in this one order too.
     *
     * @param list<array{int, string}> $providerDates provider ID and date (Y-m-d) of each list
     */
    public function lockLists(array $providerDates, bool $blocksForUpdate = false): void
    {
        $keys = [];
        foreach ($providerDates as [$providerId, $date]) {
            if ($providerId > 0) {
                $keys[sprintf('%011d|%s', $providerId, $date)] = [$providerId, $date];
            }
        }
        ksort($keys);
        // Their blocks first, shared (a block save holds its block before its patients), then
        // the patients. Every read here is a locking read, the category's too: a plain read
        // would fix the transaction's snapshot before a lock wait, and a block save's later
        // plain reads (blockSave()) would then miss a patient placed while it waited.
        $categoryId = $keys === [] ? null : $this->categoryIdLocked();
        if ($categoryId !== null) {
            foreach ($keys as [$providerId, $date]) {
                ($this->fetchRecords)(
                    'SELECT `pc_eid` FROM `openemr_postcalendar_events`'
                    . ' WHERE `pc_catid` = ? AND `pc_aid` = ? AND `pc_eventDate` <= ?'
                    . " AND (`pc_eventDate` = ? OR (`pc_recurrtype` > '0' AND `pc_endDate` >= ?))"
                    . ' ORDER BY `pc_eid`' . ($blocksForUpdate ? ' FOR UPDATE' : ' LOCK IN SHARE MODE'),
                    [$categoryId, (string) $providerId, $date, $date, $date]
                );
            }
        }
        foreach ($keys as [$providerId, $date]) {
            ($this->fetchRecords)(
                'SELECT `pc_eid` FROM `openemr_postcalendar_events`'
                . ' WHERE `pc_aid` = ? AND `pc_eventDate` = ? AND `pc_visit_list` = 1 ORDER BY `pc_eid` FOR UPDATE',
                [(string) $providerId, $date]
            );
        }
    }

    /**
     * The patients on the list's block now, with their Order # and Stop # as stored now, read
     * locked, in list order. A transaction's plain reads see the database as it was at its
     * first one, which may be before another save added a patient to the list or renumbered
     * it; a locking read sees that save. The provider's patients that day are read (in pc_eid
     * order, as lockLists() holds them) and matched to the day's blocks, as forDates() does;
     * the blocks are read locked too, so a block another save added or changed is matched.
     *
     * @return list<VisitListEntry>
     */
    private function lockedEntries(VisitList $list): array
    {
        $block = $list->block;
        $date = $block->start->format('Y-m-d');
        $schedule = $this->matcher->match(
            $this->blocks($date, $date, [$block->providerId], true),
            $this->entries($date, $date, [$block->providerId], true)
        );
        foreach ($schedule->lists as $now) {
            if (self::listKey($now) === self::listKey($list)) {
                return VisitListMatcher::inListOrder($now->entries);
            }
        }
        return [];
    }

    /**
     * These patients with their Order # and Stop # as stored now, read locked, in list order.
     *
     * @param list<VisitListEntry> $entries
     * @return list<VisitListEntry>
     */
    private function lockedAsRead(array $entries): array
    {
        if ($entries === []) {
            return [];
        }
        $eventIds = array_map(static fn(VisitListEntry $entry): int => $entry->eventId, $entries);
        $now = [];
        foreach (
            ($this->fetchRecords)(
                'SELECT `pc_eid`, `pc_aid`, `pc_eventDate`, `pc_startTime`, `pc_visit_list`, `pc_eventstatus`,'
                . ' `pc_visit_seq`, `pc_visit_stop` FROM `openemr_postcalendar_events`'
                . ' WHERE `pc_eid` IN (' . self::placeholders($eventIds) . ') ORDER BY `pc_eid` FOR UPDATE',
                $eventIds
            ) as $row
        ) {
            $eventId = self::positiveInt($row['pc_eid'] ?? null);
            if ($eventId !== null) {
                $now[$eventId] = $row;
            }
        }
        $fresh = [];
        foreach ($entries as $entry) {
            $row = $now[$entry->eventId] ?? null;
            // One that has left the list since (deleted, off the Visit List, moved) has no place
            // on it to keep.
            if ($row === null || !self::stillWhereItWas($row, $entry)) {
                continue;
            }
            $fresh[] = new VisitListEntry(
                $entry->eventId,
                $entry->patientId,
                $entry->providerId,
                $entry->start,
                self::positiveInt($row['pc_visit_seq'] ?? null),
                self::positiveInt($row['pc_visit_stop'] ?? null),
            );
        }
        return VisitListMatcher::inListOrder($fresh);
    }

    /**
     * The list a Visit List patient is on now, or null when it is not a Visit List patient,
     * is inactive, or no block claims it.
     */
    public function listOf(int $eventId): ?VisitList
    {
        if ($eventId <= 0) {
            throw new DomainException('Visit List patient event ID must be positive');
        }

        $rows = ($this->fetchRecords)(
            'SELECT `pc_aid`, `pc_eventDate`, `pc_startTime` FROM `openemr_postcalendar_events`'
            . ' WHERE `pc_eid` = ? AND `pc_visit_list` = 1 AND `pc_eventstatus` = 1',
            [$eventId]
        );
        $row = $rows[0] ?? null;
        if ($row === null) {
            return null;
        }
        $providerId = self::positiveInt($row['pc_aid'] ?? null);
        $start = self::startOf($row);
        if ($providerId === null || $start === null) {
            return null;
        }
        return $this->forDates($start, $start, [$providerId])->listFor($eventId);
    }

    /**
     * The same block occurrence's list as it is now (its patients may have changed), or null
     * when the block is no longer there.
     */
    public function current(VisitList $list): ?VisitList
    {
        $block = $list->block;
        foreach ($this->forDates($block->start, $block->start, [$block->providerId])->lists as $now) {
            if (self::listKey($now) === self::listKey($list)) {
                return $now;
            }
        }
        return null;
    }

    /**
     * Identifies a block occurrence: its event, provider, and start on that date.
     */
    private static function listKey(VisitList $list): string
    {
        return self::blockKey($list->block);
    }

    private static function blockKey(VisitListBlock $block): string
    {
        return $block->eventId . '|' . $block->providerId . '|' . $block->start->format('Y-m-d H:i:s');
    }

    /**
     * The providers a block is for (its copies share pc_multiple), sorted, whether or not it
     * has patients.
     *
     * @return list<int>
     */
    public function blockProviders(int $eventId): array
    {
        $rows = $this->seriesRows(
            'WHERE `pc_eid` = ? OR (`pc_multiple` > 0 AND `pc_multiple` ='
            . ' (SELECT `m`.`pc_multiple` FROM `openemr_postcalendar_events` AS `m` WHERE `m`.`pc_eid` = ?))',
            [$eventId, $eventId]
        );
        return self::eventsAndProviders($rows)[1];
    }

    /**
     * Before the editor saves a Visit List block: the dates the save changes and the lists on
     * them. Null when the event is not a Visit List block or no patient is on those dates, so
     * there is nothing to move.
     *
     * @param string $selectedDate the date the block was opened on (Y-m-d)
     */
    public function blockSave(int $eventId, VisitListRepeatScope $scope, string $selectedDate): ?VisitListBlockSave
    {
        if ($eventId <= 0) {
            throw new DomainException('Visit List block event ID must be positive');
        }
        $categoryId = $this->categoryId();
        if ($categoryId === null) {
            return null;
        }

        $rows = $this->seriesRows(
            'WHERE `pc_eid` = ? OR (`pc_multiple` > 0 AND `pc_multiple` ='
            . ' (SELECT `m`.`pc_multiple` FROM `openemr_postcalendar_events` AS `m` WHERE `m`.`pc_eid` = ?))',
            [$eventId, $eventId]
        );
        $first = $rows[0] ?? null;
        if ($first === null || self::positiveInt($first['pc_catid'] ?? null) !== $categoryId) {
            return null;
        }
        $seriesStart = self::startOf($first);
        if ($seriesStart === null) {
            return null;
        }

        $repeats = (self::int($first['pc_recurrtype'] ?? null) ?? 0) > 0;
        if (!$repeats) {
            $scope = VisitListRepeatScope::AllDates;
        }
        $selected = DateTimeImmutable::createFromFormat('!Y-m-d', $selectedDate);
        $scopeStart = $scope === VisitListRepeatScope::AllDates || $selected === false
            ? $seriesStart->setTime(0, 0)
            : $selected;

        [$eventIds, $providerIds] = self::eventsAndProviders($rows);
        $scopeEnd = $scope === VisitListRepeatScope::ThisDate ? $scopeStart : $this->lastPatientDate($providerIds, $scopeStart);
        if ($scopeEnd === null || $scopeEnd < $scopeStart) {
            return null;
        }

        $lists = [];
        $hasPatients = false;
        foreach ($this->forDates($scopeStart, $scopeEnd, $providerIds)->lists as $list) {
            if (in_array($list->block->eventId, $eventIds, true)) {
                $lists[] = $list;
                $hasPatients = $hasPatients || $list->entries !== [];
            }
        }
        if (!$hasPatients) {
            return null;
        }

        $pattern = $scope === VisitListRepeatScope::ThisDate
            ? [$scopeStart->format('Y-m-d')]
            : ($this->repeatPattern)($first, $scopeStart->format('Y-m-d'), $scopeEnd->format('Y-m-d'));

        return new VisitListBlockSave(
            $scope,
            $eventIds,
            $providerIds,
            self::repeatRule($first),
            $pattern,
            $scopeStart,
            $lists,
            $this->lastEventId(),
        );
    }

    /**
     * After the editor saved a Visit List block: move the patients recorded before the save
     * to the block's occurrences now (see VisitListBlockMove), keeping their Order # and
     * Stop #, then renumber each list they landed on.
     *
     * @param ?VisitListPostedBlock $posted where the editor was told to save the block; null
     *                                      when the form didn't say, and then no added event
     *                                      is taken as the block's
     */
    public function moveWithBlock(VisitListBlockSave $before, ?VisitListPostedBlock $posted): VisitListMoveResult
    {
        $categoryId = $this->categoryId();
        if ($categoryId === null) {
            return VisitListMoveResult::nothing();
        }

        // Events the save added (a date edited on its own, or a new series from a date on),
        // and for a save of every date the block's own events, if they are still there. An
        // added event counts only at the posted provider(s) and start time, and from the first
        // date the save changes or the posted date, whichever is earlier (a provider added to
        // every date gets the series' start), to a week after the posted date (a "days of the
        // week" series starts on the first of its days from that date). So another user's
        // block saved at the same moment is not taken for this one.
        $added = $posted === null ? [] : $this->seriesRows(
            'WHERE `pc_eid` > ? AND `pc_catid` = ? AND `pc_aid` IN (' . self::placeholders($posted->providerIds) . ')'
            . ' AND `pc_startTime` = ? AND `pc_eventDate` BETWEEN ? AND ?',
            [
                $before->lastEventId,
                $categoryId,
                ...array_map(strval(...), $posted->providerIds),
                $posted->startTime,
                min($posted->date, $before->scopeStart)->format('Y-m-d'),
                $posted->date->add(new DateInterval('P6D'))->format('Y-m-d'),
            ]
        );
        $kept = $before->scope === VisitListRepeatScope::AllDates && $before->eventIds !== []
            ? $this->seriesRows(
                'WHERE `pc_catid` = ? AND `pc_eid` IN (' . self::placeholders($before->eventIds) . ')',
                [$categoryId, ...$before->eventIds]
            )
            : [];
        $rows = [...$kept, ...$added];

        $starts = [];
        foreach ($rows as $row) {
            $start = self::startOf($row);
            if ($start !== null) {
                $starts[] = $start->setTime(0, 0);
            }
        }
        if ($starts === []) {
            return $this->apply(VisitListBlockMove::plan($before->lists, [], [], [], $this->today()));
        }
        $newStart = min($starts);
        [$eventIds, $providerIds] = self::eventsAndProviders($rows);

        $dateMap = [];
        if ($before->scope === VisitListRepeatScope::ThisDate || self::repeatRule($rows[0]) === $before->repeatRule) {
            // The same number of pattern dates, with room for them to fall a little further
            // apart (a "repeat on" series moved to another weekday).
            $lastBefore = $before->scopeStart;
            foreach ($before->lists as $list) {
                $lastBefore = max($lastBefore, $list->block->start->setTime(0, 0));
            }
            $days = (int) $before->scopeStart->diff($lastBefore)->days;
            $pattern = $before->scope === VisitListRepeatScope::ThisDate
                ? [$newStart->format('Y-m-d')]
                : ($this->repeatPattern)(
                    $rows[0],
                    $newStart->format('Y-m-d'),
                    $newStart->add(new DateInterval('P' . ($days * 2 + 62) . 'D'))->format('Y-m-d')
                );
            $dateMap = VisitListBlockMove::dateMap($before->pattern, $pattern);
        } else {
            foreach ($before->lists as $list) {
                $dateMap[$list->block->date()] = $list->block->date();
            }
        }

        $after = [];
        if ($dateMap !== []) {
            $from = DateTimeImmutable::createFromFormat('!Y-m-d', min($dateMap));
            $to = DateTimeImmutable::createFromFormat('!Y-m-d', max($dateMap));
            if ($from !== false && $to !== false) {
                foreach ($this->forDates($from, $to, $providerIds)->lists as $list) {
                    if (in_array($list->block->eventId, $eventIds, true)) {
                        $after[] = $list->block;
                    }
                }
            }
        }

        return $this->apply(VisitListBlockMove::plan(
            $before->lists,
            $after,
            VisitListBlockMove::providerMap($before->providerIds, $providerIds),
            $dateMap,
            $this->today()
        ));
    }

    /**
     * Carry out a move plan: number each list being moved in its order, give each patient its
     * block occurrence's date, start and provider, then renumber each list patients landed on.
     * A patient stays where it is when:
     * - a shortened block no longer reaches it and another block claims it where it is (both
     *   lists are then renumbered);
     * - it is a multi-provider copy whose new provider already has a copy of that appointment
     *   on that date;
     * - another Visit List block of the provider would claim it at the new time (the calendar
     *   shows a patient on the block that started latest, VisitListMatcher), so it would not
     *   land on its own block.
     * Each update applies only while the patient is still where it was recorded before the
     * save, so a change made meanwhile by someone else is kept.
     */
    private function apply(VisitListMovePlan $plan): VisitListMoveResult
    {
        $moved = 0;
        $keptForOtherCopy = 0;
        $takenByOtherBlock = 0;
        $targets = [];
        $claims = [];
        // The lists it leaves and joins first, in lockLists() order, as every save that
        // renumbers a list holds them: two block moves on one provider's day, or a block move
        // and an Order # save, would otherwise each hold patients the other waits for.
        $lists = [];
        foreach ($plan->from as $list) {
            $lists[] = [$list->block->providerId, $list->block->date()];
        }
        foreach ($plan->moves as $move) {
            $lists[] = [$move->to->providerId, $move->to->date()];
        }
        $this->lockLists($lists);
        // Number each list in its captured order first: at their new start, patients that
        // shared an Order # would otherwise be put in order by event ID, not by their old start.
        foreach ($plan->from as $list) {
            $this->renumberAsRead($list);
        }
        foreach ($plan->moves as $move) {
            $entry = $move->entry;
            $to = $move->to;
            if ($move->unlessClaimed) {
                $claimer = $this->claimerWhereItIs($entry);
                if ($claimer !== null) {
                    // It stays, on another list now: number both lists without it / with it.
                    $targets[self::blockKey($to)] = $to;
                    $targets[self::blockKey($claimer)] = $claimer;
                    continue;
                }
            }
            $movesAway = $entry->providerId !== $to->providerId || $entry->start->format('Y-m-d') !== $to->date();
            if ($movesAway && $this->groupHasCopy($entry->eventId, $to->providerId, $to->date())) {
                $keptForOtherCopy++;
                continue;
            }
            $key = self::blockKey($to);
            $claims[$key] ??= $this->claimsItsStart($to);
            if (!$claims[$key]) {
                $takenByOtherBlock++;
                continue;
            }
            $changed = ($this->execute)(
                'UPDATE `openemr_postcalendar_events` SET `pc_aid` = ?, `pc_eventDate` = ?, `pc_startTime` = ?,'
                . ' `pc_endTime` = ? WHERE `pc_eid` = ?' . self::STILL_THERE,
                [
                    (string) $to->providerId, $to->date(), $to->start->format('H:i:s'), $to->start->format('H:i:s'),
                    $entry->eventId, ...self::stillThereBinds($entry),
                ]
            );
            // Nothing changed when the patient was moved or taken off the list meanwhile.
            if ($changed === 0) {
                continue;
            }
            if ($entry->start->format('Y-m-d') === $to->date()) {
                // A patient already on the Flow Board that day keeps its place there: the
                // calendar finds its tracking by the appointment's date and start time.
                $this->trackerTime->move($entry->eventId, $to->date(), $entry->start->format('H:i:s'), $to->start->format('H:i:s'));
            }
            $moved++;
            $targets[$key] = $to;
        }

        foreach ($targets as $block) {
            $list = $this->current(new VisitList($block, []));
            if ($list !== null) {
                $this->renumber($list);
            }
        }

        return new VisitListMoveResult($moved, count($plan->stranded), $keptForOtherCopy, count($plan->past), $takenByOtherBlock);
    }

    /**
     * The Visit List block of the patient's provider that claims the patient where it is now,
     * or null when none does.
     */
    private function claimerWhereItIs(VisitListEntry $entry): ?VisitListBlock
    {
        $blocks = array_map(
            static fn (VisitList $list): VisitListBlock => $list->block,
            $this->forDates($entry->start, $entry->start, [$entry->providerId])->lists
        );
        return $this->matcher->blockFor($blocks, $entry);
    }

    /**
     * Whether a patient at this block occurrence's start would be shown on it, and not on
     * another Visit List block of the same provider.
     */
    private function claimsItsStart(VisitListBlock $block): bool
    {
        $blocks = array_map(
            static fn (VisitList $list): VisitListBlock => $list->block,
            $this->forDates($block->start, $block->start, [$block->providerId])->lists
        );
        $probe = new VisitListEntry(PHP_INT_MAX, 1, $block->providerId, $block->start, null, null);
        $claimer = $this->matcher->blockFor($blocks, $probe);
        return $claimer !== null && self::blockKey($claimer) === self::blockKey($block);
    }

    /**
     * Whether the row, read now, is still the patient as it was read: on a Visit List, active,
     * with the same provider, date and start (as STILL_THERE narrows a write).
     *
     * @param array<mixed> $row
     */
    private static function stillWhereItWas(array $row, VisitListEntry $entry): bool
    {
        $start = self::startOf($row);
        return self::int($row['pc_visit_list'] ?? null) === 1
            && self::int($row['pc_eventstatus'] ?? null) === 1
            && self::positiveInt($row['pc_aid'] ?? null) === $entry->providerId
            && $start !== null
            && $start->format('Y-m-d H:i:s') === $entry->start->format('Y-m-d H:i:s');
    }

    /**
     * @return list<string>
     */
    private static function stillThereBinds(VisitListEntry $entry): array
    {
        return [(string) $entry->providerId, $entry->start->format('Y-m-d'), $entry->start->format('H:i:s')];
    }

    /**
     * Today's date (Y-m-d) in the site's time zone, which the calendar's dates are in.
     */
    public function today(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d');
    }

    /**
     * Turn the patients on these lists into timed appointments on their provider's schedule:
     * in list order, one interval apart from the block's start (VisitListRelease), each one
     * interval long. They are no longer on a list, so their Order # and Stop # are cleared.
     * Lists on dates before today are left alone, as when a block moves. A patient changed
     * since the lists were read (moved, or taken off the list) is left as it is now. Returns
     * how many patients were on the lists it released.
     *
     * @param list<VisitList> $lists the lists as they were before their block was deleted or changed
     */
    public function release(array $lists, int $intervalMinutes): int
    {
        $today = $this->today();
        $released = 0;
        foreach ($lists as $list) {
            if ($list->block->date() < $today) {
                continue;
            }
            $entries = [];
            foreach ($list->entries as $entry) {
                $entries[$entry->eventId] = $entry;
            }
            foreach (VisitListRelease::starts($list, $intervalMinutes) as $eventId => $start) {
                $changed = ($this->execute)(
                    'UPDATE `openemr_postcalendar_events` SET `pc_visit_list` = 0, `pc_visit_seq` = NULL,'
                    . ' `pc_visit_stop` = NULL, `pc_startTime` = ?, `pc_endTime` = ?, `pc_duration` = ?'
                    . ' WHERE `pc_eid` = ?' . self::STILL_THERE,
                    [
                        $start->format('H:i:s'),
                        self::endTime($start, $intervalMinutes),
                        $intervalMinutes * 60,
                        $eventId,
                        ...self::stillThereBinds($entries[$eventId]),
                    ]
                );
                // One already on the Flow Board keeps its tracking at its new time.
                if ($changed > 0) {
                    $this->trackerTime->move(
                        $eventId,
                        $start->format('Y-m-d'),
                        $entries[$eventId]->start->format('H:i:s'),
                        $start->format('H:i:s')
                    );
                }
                $released += $changed;
            }
        }
        return $released;
    }

    /**
     * The end (H:i:s) of a visit starting at this time and lasting this many minutes, on the
     * same date. A visit in the day's last slot ends at 24:00:00, as the appointment editor
     * writes it, not at 00:00:00, which the open-slot search would take as the day's start.
     */
    private static function endTime(DateTimeImmutable $start, int $minutes): string
    {
        $end = (int) $start->format('G') * 60 + (int) $start->format('i') + $minutes;
        return sprintf('%02d:%02d:00', intdiv($end, 60), $end % 60);
    }

    /**
     * How many patients on these lists are on today or later: the ones release() would give
     * times to.
     *
     * @param list<VisitList> $lists
     */
    public function upcomingPatients(array $lists): int
    {
        $today = $this->today();
        $count = 0;
        foreach ($lists as $list) {
            if ($list->block->date() >= $today) {
                $count += count($list->entries);
            }
        }
        return $count;
    }

    /**
     * Whether another appointment of this appointment's multi-provider group is with this
     * provider on this date.
     */
    private function groupHasCopy(int $eventId, int $providerId, string $date): bool
    {
        return ($this->fetchRecords)(
            'SELECT `c`.`pc_eid` FROM `openemr_postcalendar_events` AS `c`'
            . ' JOIN `openemr_postcalendar_events` AS `e` ON `e`.`pc_multiple` = `c`.`pc_multiple`'
            . ' WHERE `e`.`pc_eid` = ? AND `e`.`pc_multiple` > 0 AND `c`.`pc_eid` <> `e`.`pc_eid`'
            . ' AND `c`.`pc_aid` = ? AND `c`.`pc_eventDate` = ?',
            [$eventId, (string) $providerId, $date]
        ) !== [];
    }

    /**
     * The block events matching a WHERE clause, oldest first.
     *
     * @param array<int, string|int> $binds
     * @return list<array<mixed>>
     */
    private function seriesRows(string $where, array $binds): array
    {
        return ($this->fetchRecords)(
            'SELECT `pc_eid`, `pc_aid`, `pc_catid`, `pc_eventDate`, `pc_startTime`, `pc_recurrtype`, `pc_recurrspec`'
            . ' FROM `openemr_postcalendar_events` ' . $where . ' ORDER BY `pc_eid`',
            $binds
        );
    }

    /**
     * The date of the last active Visit List patient of these providers on or after a date,
     * or null when there is none.
     *
     * @param list<int> $providerIds
     */
    private function lastPatientDate(array $providerIds, DateTimeImmutable $from): ?DateTimeImmutable
    {
        if ($providerIds === []) {
            return null;
        }
        $rows = ($this->fetchRecords)(
            'SELECT MAX(`pc_eventDate`) AS `last` FROM `openemr_postcalendar_events`'
            . ' WHERE `pc_aid` IN (' . self::placeholders($providerIds) . ')'
            . ' AND `pc_eventDate` >= ? AND `pc_visit_list` = 1 AND `pc_eventstatus` = 1',
            [...array_map(strval(...), $providerIds), $from->format('Y-m-d')]
        );
        $last = $rows[0]['last'] ?? null;
        if (!is_string($last)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $last);
        return $date === false ? null : $date;
    }

    private function lastEventId(): int
    {
        $rows = ($this->fetchRecords)('SELECT MAX(`pc_eid`) AS `last` FROM `openemr_postcalendar_events`', []);
        return self::int($rows[0]['last'] ?? null) ?? 0;
    }

    /**
     * How an event repeats, ignoring its excluded dates, so two events can be compared: its
     * repeat type and the repeat settings in pc_recurrspec.
     *
     * @param array<mixed> $row
     */
    private static function repeatRule(array $row): string
    {
        $type = self::int($row['pc_recurrtype'] ?? null) ?? 0;
        if ($type === 0) {
            return '0';
        }
        $spec = $row['pc_recurrspec'] ?? null;
        $settings = is_string($spec) ? unserialize($spec, ['allowed_classes' => false]) : null;
        if (!is_array($settings)) {
            return (string) $type;
        }
        unset($settings['exdate']);
        ksort($settings);
        return $type . json_encode($settings);
    }

    /**
     * @param list<array<mixed>> $rows
     * @return array{list<int>, list<int>} event IDs, and provider IDs sorted
     */
    private static function eventsAndProviders(array $rows): array
    {
        $eventIds = [];
        $providerIds = [];
        foreach ($rows as $row) {
            $eventId = self::positiveInt($row['pc_eid'] ?? null);
            $providerId = self::positiveInt($row['pc_aid'] ?? null);
            if ($eventId !== null) {
                $eventIds[] = $eventId;
            }
            if ($providerId !== null) {
                $providerIds[] = $providerId;
            }
        }
        $providerIds = array_values(array_unique($providerIds));
        sort($providerIds);
        return [$eventIds, $providerIds];
    }

    /**
     * The appointment and the copies sharing its pc_multiple, or sharing the given group when
     * one is known (the appointment itself may be gone).
     *
     * @return list<array<mixed>>
     */
    private function copyRows(int $eventId, ?int $multiple, bool $locked = false): array
    {
        $columns = 'SELECT `pc_eid`, `pc_aid`, `pc_multiple`, `pc_eventDate`, `pc_startTime` FROM `openemr_postcalendar_events`';
        $lock = $locked ? ' ORDER BY `pc_eid` FOR UPDATE' : '';
        if ($multiple !== null) {
            return ($this->fetchRecords)($columns . ' WHERE `pc_eid` = ? OR `pc_multiple` = ?' . $lock, [$eventId, $multiple]);
        }
        return ($this->fetchRecords)(
            $columns . ' WHERE `pc_eid` = ? OR (`pc_multiple` > 0 AND `pc_multiple` ='
            . ' (SELECT `m`.`pc_multiple` FROM `openemr_postcalendar_events` AS `m` WHERE `m`.`pc_eid` = ?))' . $lock,
            [$eventId, $eventId]
        );
    }

    /**
     * The provider and date (Y-m-d) of each copy, the list it is on or lands on.
     *
     * @param list<array<mixed>> $copyRows
     * @return list<array{int, string}>
     */
    private static function copyLists(array $copyRows): array
    {
        $lists = [];
        foreach ($copyRows as $row) {
            $start = self::startOf($row);
            $providerId = self::positiveInt($row['pc_aid'] ?? null);
            if ($start !== null && $providerId !== null) {
                $lists[] = [$providerId, $start->format('Y-m-d')];
            }
        }
        return $lists;
    }

    /**
     * The start of the provider's block that claims an appointment starting then, or null when
     * none does. A patient moved to another date (the hover box's Reschedule) takes it, so it
     * sits at the start of its new list rather than at the time its old list began.
     *
     * Also null when starting at the block's start would put the patient on another list (two
     * of the provider's blocks overlap, and the other claims that start), and for no provider:
     * the patient then keeps its time.
     */
    public function claimingBlockStart(int $providerId, DateTimeImmutable $start): ?DateTimeImmutable
    {
        if ($providerId <= 0) {
            return null;
        }
        $schedule = $this->forDates($start, $start, [$providerId]);
        $list = self::claimingList($schedule, $providerId, $start);
        if ($list === null || self::claimingList($schedule, $providerId, $list->block->start) !== $list) {
            return null;
        }
        return $list->block->start;
    }

    /**
     * When a Visit List patient of this provider starting then should start: unchanged when a
     * block claims that time, else the start of the provider's first block that day, else
     * unchanged.
     */
    private function startOnABlock(int $providerId, DateTimeImmutable $start): DateTimeImmutable
    {
        // The blocks as they are now, read locked (place() has locked them): a plain read sees
        // them as they were at the transaction's first read, maybe before a block move.
        $date = $start->format('Y-m-d');
        $schedule = $this->matcher->match($this->blocks($date, $date, [$providerId], true), []);
        if (self::claimingList($schedule, $providerId, $start) !== null) {
            return $start;
        }
        foreach ($schedule->lists as $list) {
            if ($list->block->providerId === $providerId) {
                return $list->block->start;
            }
        }
        return $start;
    }

    /**
     * The list the matcher puts a patient of this provider starting then on: of the blocks that
     * claim the time, the one that starts last, and of equal starts the first (lower pc_eid,
     * as the lists are sorted).
     */
    private static function claimingList(VisitListSchedule $schedule, int $providerId, DateTimeImmutable $start): ?VisitList
    {
        $claiming = null;
        foreach ($schedule->lists as $list) {
            if (!$list->block->claims($providerId, $start)) {
                continue;
            }
            if ($claiming === null || $list->block->start > $claiming->block->start) {
                $claiming = $list;
            }
        }
        return $claiming;
    }

    /**
     * pc_catid of the Visit List category, or null when the site has none.
     */
    public function categoryId(): ?int
    {
        $rows = ($this->fetchRecords)(
            'SELECT `pc_catid` FROM `openemr_postcalendar_categories` WHERE `pc_constant_id` = ?',
            [self::CATEGORY_CONSTANT_ID]
        );
        return self::positiveInt($rows[0]['pc_catid'] ?? null);
    }

    /**
     * As categoryId(), with a shared lock: a locking read takes no snapshot, so it can come
     * before a transaction's lock waits.
     */
    private function categoryIdLocked(): ?int
    {
        $rows = ($this->fetchRecords)(
            'SELECT `pc_catid` FROM `openemr_postcalendar_categories` WHERE `pc_constant_id` = ? LOCK IN SHARE MODE',
            [self::CATEGORY_CONSTANT_ID]
        );
        return self::positiveInt($rows[0]['pc_catid'] ?? null);
    }

    /**
     * @param non-empty-list<int> $providerIds
     * @return list<VisitListBlock>
     */
    private function blocks(string $fromDate, string $toDate, array $providerIds, bool $locked = false): array
    {
        $categoryId = $this->categoryId();
        if ($categoryId === null) {
            return [];
        }

        $rows = ($this->fetchEvents)(
            $fromDate,
            $toDate,
            ' AND e.pc_catid = ? AND e.pc_eventstatus = 1 AND e.pc_aid IN (' . self::placeholders($providerIds) . ')',
            [$categoryId, ...array_map(strval(...), $providerIds)],
            $locked
        );

        $blocks = [];
        foreach ($rows as $row) {
            $block = self::blockFromRow($row);
            if ($block !== null) {
                $blocks[] = $block;
            }
        }
        return $blocks;
    }

    /**
     * Visit List patients are single appointments, so they are read directly rather than
     * through the series expansion. Locked, they are read with a locking read (see
     * lockedEntries()).
     *
     * @param non-empty-list<int> $providerIds
     * @return list<VisitListEntry>
     */
    private function entries(string $fromDate, string $toDate, array $providerIds, bool $locked = false): array
    {
        $rows = ($this->fetchRecords)(
            'SELECT `pc_eid`, `pc_pid`, `pc_aid`, `pc_eventDate`, `pc_startTime`, `pc_visit_seq`, `pc_visit_stop`'
            . ' FROM `openemr_postcalendar_events`'
            . ' WHERE `pc_aid` IN (' . self::placeholders($providerIds) . ')'
            . ' AND `pc_eventDate` BETWEEN ? AND ? AND `pc_visit_list` = 1 AND `pc_eventstatus` = 1'
            . ($locked ? ' ORDER BY `pc_eid` FOR UPDATE' : ''),
            [...array_map(strval(...), $providerIds), $fromDate, $toDate]
        );

        $entries = [];
        foreach ($rows as $row) {
            $entry = self::entryFromRow($row);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }
        return $entries;
    }

    /**
     * A block occurrence from a fetchEvents() row, or null for a row missing what a block
     * needs. fetchEvents() gives the provider as uprovider_id and each occurrence's date as
     * pc_eventDate.
     *
     * @param array<mixed> $row
     */
    private static function blockFromRow(array $row): ?VisitListBlock
    {
        $eventId = self::positiveInt($row['pc_eid'] ?? null);
        $providerId = self::positiveInt($row['uprovider_id'] ?? null);
        $start = self::startOf($row);
        if ($eventId === null || $providerId === null || $start === null) {
            return null;
        }

        $durationSeconds = self::nonNegativeInt($row['pc_duration'] ?? null) ?? 0;

        return new VisitListBlock(
            $eventId,
            $providerId,
            self::nonNegativeInt($row['pc_facility'] ?? null) ?? 0,
            $start,
            $start->add(new DateInterval('PT' . $durationSeconds . 'S'))
        );
    }

    /**
     * @param array<mixed> $row
     */
    private static function entryFromRow(array $row): ?VisitListEntry
    {
        $eventId = self::positiveInt($row['pc_eid'] ?? null);
        $patientId = self::positiveInt($row['pc_pid'] ?? null);
        $providerId = self::positiveInt($row['pc_aid'] ?? null);
        $start = self::startOf($row);
        if ($eventId === null || $patientId === null || $providerId === null || $start === null) {
            return null;
        }

        return new VisitListEntry(
            $eventId,
            $patientId,
            $providerId,
            $start,
            self::int($row['pc_visit_seq'] ?? null),
            self::int($row['pc_visit_stop'] ?? null)
        );
    }

    /**
     * When a row starts, or null for a row without a usable date.
     *
     * @param array<mixed> $row
     */
    private static function startOf(array $row): ?DateTimeImmutable
    {
        $date = $row['pc_eventDate'] ?? null;
        $time = $row['pc_startTime'] ?? null;
        if (!is_string($date) || $date === '0000-00-00') {
            return null;
        }
        if (!is_string($time) || $time === '') {
            $time = '00:00:00';
        }

        $start = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $date . ' ' . $time,
            new DateTimeZone(date_default_timezone_get())
        );
        return $start === false ? null : $start;
    }

    /**
     * An integer from a database value: an int, or a string of digits with an optional
     * leading minus. Anything else (null, empty, text) is null.
     */
    private static function int(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value)) {
            return null;
        }
        $parsed = filter_var(trim($value), FILTER_VALIDATE_INT);
        return $parsed === false ? null : $parsed;
    }

    private static function positiveInt(mixed $value): ?int
    {
        $int = self::int($value);
        return $int !== null && $int > 0 ? $int : null;
    }

    private static function nonNegativeInt(mixed $value): ?int
    {
        $int = self::int($value);
        return $int !== null && $int >= 0 ? $int : null;
    }

    /**
     * @param non-empty-list<int> $values
     */
    private static function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    /**
     * Events between two dates, worked out by the calendar's own fetchEvents().
     *
     * Locked, the rows are read with a shared lock, so they are the rows as committed now rather
     * than as the transaction's first plain read saw them. fetchEvents() is then given its query,
     * which reads the events alone (the provider as uprovider_id, as its own query gives it) and
     * not the rows it joins, which a locking read would lock too.
     *
     * @param array<int, string|int> $binds
     * @return list<array<mixed>>
     */
    private static function fetchCalendarEvents(string $from, string $to, string $where, array $binds, bool $locked = false): array
    {
        require_once OEGlobalsBag::getInstance()->getSrcDir() . '/appointments.inc.php';
        if (!$locked) {
            $events = fetchEvents($from, $to, $where, null, false, 0, $binds);
        } else {
            $events = fetchEvents(
                $from,
                $to,
                null,
                null,
                false,
                0,
                [$from, $to, $from, $to, ...$binds],
                'SELECT e.pc_eventDate, e.pc_endDate, e.pc_startTime, e.pc_endTime, e.pc_duration, e.pc_recurrtype,'
                . ' e.pc_recurrspec, e.pc_recurrfreq, e.pc_catid, e.pc_eid, e.pc_aid AS uprovider_id, e.pc_facility'
                . ' FROM openemr_postcalendar_events AS e'
                . " WHERE ((e.pc_endDate >= ? AND e.pc_eventDate <= ? AND e.pc_recurrtype > '0')"
                . ' OR (e.pc_eventDate >= ? AND e.pc_eventDate <= ?))' . $where
                . ' ORDER BY e.pc_eventDate, e.pc_startTime LOCK IN SHARE MODE'
            );
        }
        return array_values(array_filter($events, is_array(...)));
    }

    /**
     * The dates an event row repeats on from one date to another, worked out by the calendar's
     * own fetchEvents() with the row's excluded dates removed.
     *
     * @param array<mixed> $row a row with pc_eid and pc_recurrspec
     * @return list<string>
     */
    private static function calendarRepeatPattern(array $row, string $from, string $to): array
    {
        $eventId = self::positiveInt($row['pc_eid'] ?? null);
        if ($eventId === null) {
            return [];
        }
        $spec = $row['pc_recurrspec'] ?? null;
        $settings = is_string($spec) ? unserialize($spec, ['allowed_classes' => false]) : null;
        if (is_array($settings)) {
            $settings['exdate'] = '';
        }

        require_once OEGlobalsBag::getInstance()->getSrcDir() . '/appointments.inc.php';
        $events = fetchEvents(
            $from,
            $to,
            null,
            null,
            false,
            0,
            [is_array($settings) ? serialize($settings) : '', $eventId],
            'SELECT e.pc_eventDate, e.pc_endDate, e.pc_startTime, e.pc_endTime, e.pc_duration, e.pc_recurrtype,'
            . ' ? AS pc_recurrspec, e.pc_recurrfreq, e.pc_catid, e.pc_eid FROM openemr_postcalendar_events AS e'
            . ' WHERE e.pc_eid = ?'
        );

        $dates = [];
        foreach ($events as $event) {
            $date = is_array($event) ? ($event['pc_eventDate'] ?? null) : null;
            if (is_string($date) && $date >= $from && $date <= $to) {
                $dates[$date] = $date;
            }
        }
        sort($dates);
        return $dates;
    }
}
