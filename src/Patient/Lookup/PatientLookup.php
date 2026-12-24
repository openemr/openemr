<?php

/**
 * The live patient search behind the appointment dialog's Patient box and the Patient Finder
 * popup: name, DOB, any phone number or ID, as the person types.
 *
 * It runs the Patient Finder's own search (PatientFinderQueryBuilder) for each way the term
 * can be read, so a name, date or phone number matches here as it does in the finder, and
 * the finder's custom filter (PatientFinderFilterEvent) hides the same patients here.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Lookup;

use Composer\Pcre\Preg;
use OpenEMR\Events\BoundFilter;
use OpenEMR\Events\PatientFinder\PatientFinderFilterEvent;
use OpenEMR\Services\PatientFinder\PatientFinderColumn;
use OpenEMR\Services\PatientFinder\PatientFinderColumnList;
use OpenEMR\Services\PatientFinder\PatientFinderQueryBuilder;
use OpenEMR\Services\PatientFinder\PatientFinderRequest;
use OpenEMR\Services\PatientFinder\PatientFinderSearchMode;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final readonly class PatientLookup
{
    /** The most patients listed. */
    public const LIMIT = 20;

    /** Whether the patient has a date of death. A zero date, which old data may have, is none. */
    private const DECEASED = 'IFNULL(YEAR(patient_data.deceased_date), 0) > 0';

    private const LISTED_LAST_KEY = 'lookup_listed_last';
    private const DECEASED_KEY = 'lookup_deceased';
    private const LONGER_ID_KEY = 'lookup_longer_id';

    /**
     * The phone numbers shown, in the order the first one on file is picked. These are the
     * numbers a phone search matches (PatientFinderSearchMode::Phone).
     */
    private const PHONES = ['phone_cell', 'phone_home', 'phone_biz', 'phone_contact'];

    /** @var \Closure(string, array<int, string|int>): list<array<mixed>> */
    private \Closure $fetchRecords;

    /**
     * @param callable(string, array<int, string|int>): list<array<mixed>> $fetchRecords
     */
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private PatientFinderQueryBuilder $builder,
        private PatientLookupRestriction $restriction,
        callable $fetchRecords,
    ) {
        $this->fetchRecords = \Closure::fromCallable($fetchRecords);
    }

    public function find(PatientLookupTerm $term): PatientLookupResult
    {
        if ($term->modes() === []) {
            return new PatientLookupResult(incomplete: true);
        }
        $columns = self::columns();
        $filter = $this->filter($columns);
        $found = [];
        $exactIds = [];
        $more = false;
        foreach ($term->modes() as $mode) {
            $byId = $mode === PatientFinderSearchMode::ExternalId;
            // Active, living patients first, then by name.
            $sort = [['index' => 0, 'dir' => 'ASC'], ['index' => 1, 'dir' => 'ASC']];
            $searched = $columns;
            if ($byId) {
                // The patient whose whole ID was typed comes before those, so the limit keeps them.
                array_unshift($sort, ['index' => count($columns), 'dir' => 'ASC']);
                $searched[] = self::longerIdColumn($term->text);
            }
            $request = new PatientFinderRequest(
                echo: 0,
                displayStart: 0,
                // One more than are listed, to learn whether there are more.
                displayLength: self::LIMIT + 1,
                globalSearch: $term->text,
                exactSearch: false,
                anySearch: false,
                columnKeys: [],
                sortColumns: $sort,
                columnSearches: [],
                searchMode: $mode,
                columnList: PatientFinderColumnList::PatientList,
                showInactive: true,
            );
            $plan = $this->builder->build($searched, $request, $this->restricted($filter, $mode), $mode->globalSearchColumns());
            $rows = ($this->fetchRecords)($plan->dataSql, $plan->dataBinds);
            $more = $more || count($rows) > self::LIMIT;
            foreach (array_slice($rows, 0, self::LIMIT) as $row) {
                $match = self::match($row, $mode, $term->text);
                if ($match !== null) {
                    $found[$match->pid] ??= $match;
                    if ($byId && mb_strlen($match->externalId) === mb_strlen($term->text)) {
                        $exactIds[$match->pid] = true;
                    }
                }
            }
        }

        $patients = array_values($found);
        usort($patients, static fn(PatientMatch $a, PatientMatch $b): int =>
            isset($exactIds[$b->pid]) <=> isset($exactIds[$a->pid]) ?: self::compare($a, $b));
        return new PatientLookupResult(
            array_slice($patients, 0, self::LIMIT),
            $more || count($patients) > self::LIMIT
        );
    }

    /**
     * The columns each search selects and sorts by. The first two are the sort.
     *
     * @return list<PatientFinderColumn>
     */
    private static function columns(): array
    {
        return [
            PatientFinderColumn::fromSql(
                self::LISTED_LAST_KEY,
                'Inactive or deceased',
                '(patient_data.active = 0 OR ' . self::DECEASED . ')',
                searchable: false,
            ),
            PatientFinderColumn::fromTable(PatientFinderQueryBuilder::NAME_KEY, 'Name', searchable: false),
            PatientFinderColumn::fromTable(PatientFinderQueryBuilder::DOB_KEY, 'DOB', searchable: false, sortable: false),
            PatientFinderColumn::fromTable('phone_cell', 'Mobile Phone', searchable: false, sortable: false),
            PatientFinderColumn::fromTable('phone_home', 'Home Phone', searchable: false, sortable: false),
            PatientFinderColumn::fromTable('phone_biz', 'Work Phone', searchable: false, sortable: false),
            PatientFinderColumn::fromTable('phone_contact', 'Emergency Phone', searchable: false, sortable: false),
            PatientFinderColumn::fromTable('pubpid', 'External ID', searchable: false, sortable: false),
            PatientFinderColumn::fromSql(
                self::DECEASED_KEY,
                'Deceased',
                self::DECEASED,
                searchable: false,
                sortable: false,
            ),
        ];
    }

    /**
     * Whether the ID is longer than what was typed. An ID search finds the IDs that start with
     * the term, so one that is no longer is the whole ID.
     */
    private static function longerIdColumn(string $term): PatientFinderColumn
    {
        return PatientFinderColumn::fromSql(
            self::LONGER_ID_KEY,
            'Longer ID',
            '(CHAR_LENGTH(TRIM(patient_data.pubpid)) > ' . mb_strlen($term) . ')',
            searchable: false,
        );
    }

    /**
     * The finder's custom filter, so a module that hides patients from the finder hides
     * them here too.
     *
     * @param list<PatientFinderColumn> $columns
     */
    private function filter(array $columns): BoundFilter
    {
        $keys = array_map(static fn(PatientFinderColumn $column): string => $column->key, $columns);
        $event = new PatientFinderFilterEvent(new BoundFilter(), $keys);
        $this->dispatcher->dispatch($event, PatientFinderFilterEvent::EVENT_HANDLE);
        return $event->getBoundFilter();
    }

    /**
     * The finder's filter, narrowed to the patients the user may see for this search.
     */
    private function restricted(BoundFilter $filter, PatientFinderSearchMode $mode): BoundFilter
    {
        $restriction = $this->restriction->clauseFor($mode);
        if ($restriction === null) {
            return $filter;
        }
        [$clause, $binds] = $restriction;
        $restricted = new BoundFilter();
        $restricted->setFilterClause('( ' . $filter->getFilterClause() . ' ) AND ' . $clause);
        $restricted->setBoundValues([...$filter->getBoundValues(), ...$binds]);
        return $restricted;
    }

    /**
     * @param array<mixed> $row
     */
    private static function match(array $row, PatientFinderSearchMode $mode, string $term): ?PatientMatch
    {
        $pid = $row['pid'] ?? null;
        if (!is_numeric($pid) || (int) $pid <= 0) {
            return null;
        }
        $dob = self::text($row, 'DOB');
        return new PatientMatch(
            (int) $pid,
            self::text($row, 'pubpid'),
            self::text($row, 'lname'),
            self::text($row, 'fname'),
            self::text($row, 'mname'),
            Preg::isMatch('/^\d{4}-\d{2}-\d{2}$/', $dob) && $dob !== '0000-00-00' ? $dob : null,
            self::phone($row, $mode, $term),
            self::flag($row, PatientFinderQueryBuilder::ACTIVE_ALIAS) === false,
            self::flag($row, self::DECEASED_KEY) === true,
        );
    }

    /**
     * The number a phone search matched, or else the first number on file. A number typed
     * with its country code matches the number stored without it, as the search does.
     *
     * @param array<mixed> $row
     */
    private static function phone(array $row, PatientFinderSearchMode $mode, string $term): string
    {
        $digits = $mode === PatientFinderSearchMode::Phone ? $mode->normalizeTerm($term) : '';
        $withoutCountryCode = $digits === '' ? [] : $mode->withoutCountryCode($digits);
        $first = '';
        foreach (self::PHONES as $field) {
            $phone = self::text($row, $field);
            if ($phone === '') {
                continue;
            }
            $number = $mode->normalizeTerm($phone);
            if ($digits !== '' && (str_contains($number, $digits) || in_array($number, $withoutCountryCode, true))) {
                return $phone;
            }
            if ($first === '') {
                $first = $phone;
            }
        }
        return $first;
    }

    /**
     * @param array<mixed> $row
     */
    private static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }

    /**
     * A 0/1 column as a bool, or null when the row lacks it.
     *
     * @param array<mixed> $row
     */
    private static function flag(array $row, string $key): ?bool
    {
        $value = $row[$key] ?? null;
        return is_numeric($value) ? (int) $value !== 0 : null;
    }

    private static function compare(PatientMatch $a, PatientMatch $b): int
    {
        return [$a->listedLast(), mb_strtolower($a->lname), mb_strtolower($a->fname), mb_strtolower($a->mname), $a->pid]
            <=> [$b->listedLast(), mb_strtolower($b->lname), mb_strtolower($b->fname), mb_strtolower($b->mname), $b->pid];
    }
}
