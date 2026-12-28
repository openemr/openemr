<?php

/**
 * Reads the audit chain for the tamper report.
 *
 * Queries go through the no-log path. A logged read would append a new link
 * while the chain was being checked.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Core\OEGlobalsBag;

final class AuditChainReader
{
    private const int BATCH = 500;

    private const string ROW_COLUMNS = 'c.log_id, c.checksum, c.checksum_api, c.chain'
        . ', l.date, l.event, l.category, l.user, l.groupname, l.comments, l.user_notes'
        . ', l.patient_id, l.success, l.crt_user, l.log_from, l.menu_item_id, l.ccda_doc_id'
        . ', a.log_id AS api_log_id, a.user_id, a.client_id, a.patient_id AS api_patient_id'
        . ', a.ip_address, a.method, a.request, a.request_url, a.request_body, a.response, a.created_time';

    /**
     * @return list<AuditChainFailureItem>
     */
    public static function failures(string $start, string $end): array
    {
        return self::report($start, $end)['failures'];
    }

    /**
     * @return array{failures: list<AuditChainFailureItem>, anchored: bool}
     */
    public static function report(string $start, string $end): array
    {
        try {
            $found = QueryUtils::querySingleRow("SHOW TABLES LIKE 'log_chain_anchor'", [], false);
        } catch (SqlQueryException $failure) {
            return ['failures' => self::reported($failure), 'anchored' => false];
        }
        if (!is_array($found)) {
            return ['failures' => [new AuditChainFailureItem(AuditChainFailure::Upgrade)], 'anchored' => false];
        }

        try {
            $key = AuditChainKey::fromSiteDirectory(
                OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'),
                false,
            )->value();
        } catch (\RuntimeException) {
            return ['failures' => [new AuditChainFailureItem(AuditChainFailure::Key)], 'anchored' => false];
        }

        // One snapshot, so a row committed while the report runs cannot
        // appear after the anchor and look like a deleted tail.
        // A site can leave the server on read committed. Ask for a
        // repeatable read before this report's own transaction. A caller
        // that already opened one keeps that transaction.
        $opened = !QueryUtils::isInTransaction();
        try {
            if (!$opened) {
                return self::check(new AuditChainDatabaseRows(), $start, $end, $key);
            }

            QueryUtils::sqlStatementThrowException(self::repeatableReadStatement(), [], true);
            /** @var array{failures: list<AuditChainFailureItem>, anchored: bool} $result */
            $result = QueryUtils::inTransaction(
                static fn (): array => self::check(new AuditChainDatabaseRows(), $start, $end, $key),
            );

            return $result;
        } catch (SqlQueryException $failure) {
            return ['failures' => self::reported($failure), 'anchored' => false];
        }
    }

    /**
     * A missing table or column is an upgrade. Any other SQL failure is a read error.
     *
     * Driver numbers are the exception code, or a standalone token in the
     * text. A number buried in an account name is not a missing table.
     */
    public static function kindForQueryFailure(SqlQueryException $failure): AuditChainFailure
    {
        $code = $failure->getCode();
        if ($code === 1146 || $code === 1054) {
            return AuditChainFailure::Upgrade;
        }

        $text = strtolower($failure->sqlError . ' ' . $failure->getMessage());
        if (
            str_contains($text, '42s02')
            || str_contains($text, '42s22')
            || self::hasStandaloneCode($text, '1146')
            || self::hasStandaloneCode($text, '1054')
            || str_contains($text, "doesn't exist")
            || str_contains($text, 'unknown column')
            || str_contains($text, 'base table or view not found')
        ) {
            return AuditChainFailure::Upgrade;
        }

        return AuditChainFailure::Read;
    }

    /**
     * @return list<AuditChainFailureItem>
     */
    private static function reported(SqlQueryException $failure): array
    {
        if (self::kindForQueryFailure($failure) === AuditChainFailure::Read) {
            ServiceContainer::getLogger()->error('The audit chain could not be read', [
                'exception' => $failure,
            ]);
        }

        return [new AuditChainFailureItem(self::kindForQueryFailure($failure))];
    }

    private static function hasStandaloneCode(string $text, string $code): bool
    {
        $length = strlen($code);
        $offset = 0;
        while (($at = strpos($text, $code, $offset)) !== false) {
            $before = $at === 0 ? '' : $text[$at - 1];
            $afterAt = $at + $length;
            $after = $afterAt >= strlen($text) ? '' : $text[$afterAt];
            if (($before === '' || !ctype_alnum($before)) && ($after === '' || !ctype_alnum($after))) {
                return true;
            }
            $offset = $at + 1;
        }

        return false;
    }

    /**
     * The report's own transaction reads one snapshot.
     * OpenEMR does not set the server isolation level.
     */
    public static function repeatableReadStatement(): string
    {
        return 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';
    }

    /**
     * The same walk, with the queries supplied by the caller.
     *
     * @return list<AuditChainFailureItem>
     */
    public static function failuresFrom(AuditChainRows $rows, string $start, string $end, string $key): array
    {
        return self::reportFrom($rows, $start, $end, $key)['failures'];
    }

    /**
     * The same walk, returning whether a stored anchor was compared.
     *
     * @return array{failures: list<AuditChainFailureItem>, anchored: bool}
     */
    public static function reportFrom(AuditChainRows $rows, string $start, string $end, string $key): array
    {
        return self::check($rows, $start, $end, $key);
    }

    /**
     * @return array{failures: list<AuditChainFailureItem>, anchored: bool}
     */
    private static function check(AuditChainRows $rows, string $start, string $end, string $key): array
    {
        $bounds = [$start, $end];
        // The date window picks the first and last log id to report. The walk
        // then includes every link between those ids. A row whose date falls
        // outside the window can still sit between them, and dropping it
        // would look like a break in the chain. A chain row whose version
        // was lowered still belongs in that window. Rows from before the
        // chain have no chain value, so they stay out.
        $span = $rows->one(
            'SELECT MIN(c.log_id) AS min_id, MAX(c.log_id) AS max_id'
            . ' FROM log_comment_encrypt c'
            . ' INNER JOIN log l ON l.id = c.log_id'
            . " WHERE (c.version = 5 OR (c.chain IS NOT NULL AND c.chain <> ''))"
            . ' AND ((l.date >= ? AND l.date <= ?) OR l.date IS NULL)',
            $bounds,
        );

        $previous = AuditChain::genesis();
        $minId = self::scalar(is_array($span) ? ($span['min_id'] ?? null) : null);
        $maxId = self::scalar(is_array($span) ? ($span['max_id'] ?? null) : null);
        $checker = new AuditChainChecker($previous, $key);
        $walkFinished = true;
        if ($minId !== '' && $maxId !== '') {
            $earlier = $rows->one(
                'SELECT c.chain FROM log_comment_encrypt c'
                . ' INNER JOIN log l ON l.id = c.log_id'
                . " WHERE c.chain IS NOT NULL AND c.chain != ''"
                . ' AND c.log_id < ?'
                . ' ORDER BY c.log_id DESC LIMIT 1',
                [$minId],
            );
            $earlierChain = is_array($earlier) ? ($earlier['chain'] ?? null) : null;
            if (is_string($earlierChain) && $earlierChain !== '') {
                $checker = new AuditChainChecker($earlierChain, $key);
            }

            $walkFinished = self::walkWindow($rows, $checker, $minId, $maxId);
            if ($walkFinished) {
                $next = $rows->one(
                    'SELECT ' . self::ROW_COLUMNS
                    . ' FROM log_comment_encrypt c'
                    . ' INNER JOIN log l ON l.id = c.log_id'
                    . ' LEFT JOIN api_log a ON a.log_id = c.log_id'
                    . " WHERE c.chain IS NOT NULL AND c.chain != '' AND c.log_id > ?"
                    . ' ORDER BY c.log_id ASC LIMIT 1',
                    [$maxId],
                );
                if (is_array($next)) {
                    self::addRow($checker, $next);
                }
            }
        } else {
            [$checker, $walkFinished] = self::linkAcrossEmptyWindow($rows, $start, $end, $key);
        }

        self::noteUnchainedRows($rows, $checker, $start, $end);

        $failures = $checker->failures();
        foreach (
            $rows->many(
                'SELECT l.id AS log_id FROM log l'
                . ' INNER JOIN log_comment_encrypt c ON c.log_id = l.id'
                . " WHERE c.version = 6 AND (c.chain IS NULL OR c.chain = '')"
                . ' AND ((l.date >= ? AND l.date <= ?) OR l.date IS NULL)'
                . ' ORDER BY l.id ASC LIMIT 1',
                [$start, $end],
            ) as $checksum
        ) {
            $failures[] = new AuditChainFailureItem(
                AuditChainFailure::Checksum,
                self::scalar($checksum['log_id'] ?? null),
            );
        }
        $anchor = $rows->one(
            'SELECT log_id, chain FROM log_chain_anchor WHERE id = 1',
            [],
        );
        $linked = $rows->one(
            "SELECT log_id FROM log_comment_encrypt"
            . " WHERE (chain IS NOT NULL AND chain <> '')"
            . " OR (version = 5 AND (chain IS NULL OR chain = '')) LIMIT 1",
            [],
        );
        $ledgerHasLink = is_array($linked);
        if (!is_array($anchor)) {
            if ($ledgerHasLink) {
                $failures[] = new AuditChainFailureItem(AuditChainFailure::Anchor);
            }

            return ['failures' => $failures, 'anchored' => false];
        }

        $anchorLogId = self::scalar($anchor['log_id'] ?? null);
        $anchorChain = $anchor['chain'] ?? null;
        if ($anchorLogId === '' || $anchorLogId === '0' || !is_string($anchorChain)) {
            if ($ledgerHasLink) {
                $failures[] = new AuditChainFailureItem(AuditChainFailure::Anchor);
            }

            return ['failures' => $failures, 'anchored' => false];
        }

        $stored = $rows->one(
            'SELECT c.chain FROM log_comment_encrypt c INNER JOIN log l ON l.id = c.log_id WHERE log_id = ?',
            [$anchorLogId],
        );
        $storedChain = is_array($stored) ? ($stored['chain'] ?? null) : null;
        $anchorDeleted = AuditChainChecker::anchorDeleted($anchorLogId, $anchorChain, is_string($storedChain) ? $storedChain : null);
        if ($anchorDeleted) {
            $failures[] = new AuditChainFailureItem(AuditChainFailure::Anchor);
        }
        $newer = $rows->one(
            "SELECT log_id FROM log_comment_encrypt"
            . " WHERE ((chain IS NOT NULL AND chain <> '')"
            . " OR (version = 5 AND (chain IS NULL OR chain = '')))"
            . " AND log_id > ? LIMIT 1",
            [$anchorLogId],
        );
        $hasNewer = is_array($newer);
        if ($hasNewer) {
            $failures[] = new AuditChainFailureItem(AuditChainFailure::Anchor);
        }

        return ['failures' => $failures, 'anchored' => $walkFinished && !$anchorDeleted && !$hasNewer];
    }

    /**
     * The window is read in pages so a long range does not load every
     * API body at once. The checker carries the link from one page to
     * the next. A source that ignores the limit stops once the cursor
     * does not move, and that stop is an unfinished walk.
     */
    private static function walkWindow(AuditChainRows $rows, AuditChainChecker $checker, string $minId, string $maxId): bool
    {
        $cursor = $minId;
        $first = true;
        $guard = 0;
        while ($guard < 100000) {
            $guard++;
            $comparison = $first ? 'c.log_id >= ?' : 'c.log_id > ?';
            $batch = $rows->many(
                'SELECT ' . self::ROW_COLUMNS
                . ' FROM log_comment_encrypt c'
                . ' INNER JOIN log l ON l.id = c.log_id'
                . ' LEFT JOIN api_log a ON a.log_id = c.log_id'
                . " WHERE c.chain IS NOT NULL AND c.chain != ''"
                . ' AND ' . $comparison . ' AND c.log_id <= ?'
                . ' ORDER BY c.log_id ASC LIMIT ' . self::BATCH,
                [$cursor, $maxId],
            );
            if ($batch === []) {
                return true;
            }
            $last = $cursor;
            foreach ($batch as $row) {
                self::addRow($checker, $row);
                $id = self::scalar(self::column($row, 'log_id'));
                if ($id !== '') {
                    $last = $id;
                }
            }
            $first = false;
            if ($last === $maxId || count($batch) < self::BATCH) {
                return true;
            }
            if ($last === $cursor) {
                $checker->unfinished();
                return false;
            }
            $cursor = $last;
        }

        $checker->unfinished();

        return false;
    }

    /**
     * A date window with no chained row still has to connect the link
     * before it to the link after it. Deleting that day otherwise reports
     * a clean chain.
     *
     * @return array{AuditChainChecker, bool}
     */
    private static function linkAcrossEmptyWindow(AuditChainRows $rows, string $start, string $end, string $key): array
    {
        $before = $rows->one(
            'SELECT ' . self::ROW_COLUMNS
            . ' FROM log_comment_encrypt c'
            . ' INNER JOIN log l ON l.id = c.log_id'
            . ' LEFT JOIN api_log a ON a.log_id = c.log_id'
            . " WHERE c.chain IS NOT NULL AND c.chain != '' AND l.date < ?"
            . ' ORDER BY c.log_id DESC LIMIT 1',
            [$start],
        );
        $after = $rows->one(
            'SELECT ' . self::ROW_COLUMNS
            . ' FROM log_comment_encrypt c'
            . ' INNER JOIN log l ON l.id = c.log_id'
            . ' LEFT JOIN api_log a ON a.log_id = c.log_id'
            . " WHERE c.chain IS NOT NULL AND c.chain != '' AND l.date > ?"
            . ' ORDER BY c.log_id ASC LIMIT 1',
            [$end],
        );
        $beforeId = is_array($before) ? self::scalar($before['log_id'] ?? null) : '';
        $afterId = is_array($after) ? self::scalar($after['log_id'] ?? null) : '';
        if ($beforeId !== '' && $afterId !== '') {
            $low = $beforeId;
            $high = $afterId;
            if (self::idIsAfter($low, $high)) {
                $low = $afterId;
                $high = $beforeId;
            }
            $checker = new AuditChainChecker(self::chainBefore($rows, $low), $key);
            $complete = self::walkWindow($rows, $checker, $low, $high);
            if ($complete) {
                self::verifyNextChainedRow($rows, $checker, $high);
            }

            return [$checker, $complete];
        }

        $boundId = $beforeId !== '' ? $beforeId : $afterId;
        $checker = new AuditChainChecker(
            $boundId === '' ? AuditChain::genesis() : self::chainBefore($rows, $boundId),
            $key,
        );
        if (is_array($before)) {
            self::addRow($checker, $before);
        }
        if (is_array($after)) {
            self::addRow($checker, $after);
        }
        if ($boundId !== '') {
            self::verifyNextChainedRow($rows, $checker, $boundId);
        }

        return [$checker, true];
    }

    /**
     * Check the immediate chained successor after $afterLogId so deletions
     * across out-of-order timestamps (e.g. DST fall-back) or past a single
     * boundary row still trigger a chain break.
     */
    private static function verifyNextChainedRow(AuditChainRows $rows, AuditChainChecker $checker, string $afterLogId): void
    {
        $next = $rows->one(
            'SELECT ' . self::ROW_COLUMNS
            . ' FROM log_comment_encrypt c'
            . ' INNER JOIN log l ON l.id = c.log_id'
            . ' LEFT JOIN api_log a ON a.log_id = c.log_id'
            . " WHERE c.chain IS NOT NULL AND c.chain != '' AND c.log_id > ?"
            . ' ORDER BY c.log_id ASC LIMIT 1',
            [$afterLogId],
        );
        if (is_array($next)) {
            self::addRow($checker, $next);
        }
    }

    /**
     * A log row at or after the first chained id, with no chain of its own,
     * is a row the chain walk would not see. Version 6 is a checksum stored
     * with no chain link, so that row is not one of these.
     */
    private static function noteUnchainedRows(AuditChainRows $rows, AuditChainChecker $checker, string $start, string $end): void
    {
        $limit = $checker->remaining();
        if ($limit < 1) {
            return;
        }
        $first = $rows->one(
            "SELECT MIN(log_id) AS min_id FROM log_comment_encrypt"
            . " WHERE (chain IS NOT NULL AND chain <> '')"
            . " OR (version = 5 AND (chain IS NULL OR chain = ''))",
            [],
        );
        $firstId = self::scalar(is_array($first) ? ($first['min_id'] ?? null) : null);
        $afterFirstLink = $firstId === ''
            ? '1 = 0'
            : "l.id >= ? AND (c.log_id IS NULL OR ((c.chain IS NULL OR c.chain = '') AND (c.version IS NULL OR c.version <> 6)))";
        $params = $firstId === '' ? [$start, $end] : [$start, $end, $firstId];
        $gaps = $rows->many(
            'SELECT l.id AS log_id FROM log l'
            . ' LEFT JOIN log_comment_encrypt c ON c.log_id = l.id'
            . ' WHERE ((l.date >= ? AND l.date <= ?) OR l.date IS NULL)'
            . " AND ((c.version = 5 AND (c.chain IS NULL OR c.chain = '')) OR (" . $afterFirstLink . "))"
            . ' ORDER BY l.id ASC LIMIT ' . $limit,
            $params,
        );
        foreach ($gaps as $gap) {
            $checker->add(self::scalar($gap['log_id'] ?? null), '', null);
        }
    }

    private static function chainBefore(AuditChainRows $rows, string $logId): string
    {
        $earlier = $rows->one(
            'SELECT c.chain FROM log_comment_encrypt c'
            . ' INNER JOIN log l ON l.id = c.log_id'
            . " WHERE c.chain IS NOT NULL AND c.chain != ''"
            . ' AND c.log_id < ?'
            . ' ORDER BY c.log_id DESC LIMIT 1',
            [$logId],
        );
        $earlierChain = is_array($earlier) ? ($earlier['chain'] ?? null) : null;
        if (is_string($earlierChain) && $earlierChain !== '') {
            return $earlierChain;
        }

        return AuditChain::genesis();
    }

    /**
     * Numeric log ids compare by magnitude. A longer digit string is later.
     */
    private static function idIsAfter(string $left, string $right): bool
    {
        if (ctype_digit($left) && ctype_digit($right)) {
            $left = ltrim($left, '0');
            $right = ltrim($right, '0');
            $left = $left === '' ? '0' : $left;
            $right = $right === '' ? '0' : $right;
            if (strlen($left) !== strlen($right)) {
                return strlen($left) > strlen($right);
            }

            return $left > $right;
        }

        return $left > $right;
    }

    /**
     * @param array<mixed> $row
     */
    private static function addRow(AuditChainChecker $checker, array $row): void
    {
        $checksum = self::column($row, 'checksum');
        $chain = self::column($row, 'chain');
        $checksumApi = self::column($row, 'checksum_api');
        $logId = self::scalar(self::column($row, 'log_id'));
        $stored = is_string($checksum) ? $checksum : '';
        if ($stored !== '' && !AuditChain::acceptsStored($stored, self::logValues($row))) {
            $checker->rejectContent($logId);
        }
        $storedApi = is_string($checksumApi) ? $checksumApi : '';
        if ($storedApi !== '' && !AuditChain::acceptsStored($storedApi, self::apiValues($row))) {
            $checker->rejectContent($logId);
        }
        $checker->add(
            $logId,
            $stored,
            is_string($chain) ? $chain : null,
            $storedApi,
        );
    }

    /**
     * @param array<mixed> $row
     * @return list<mixed>
     */
    private static function logValues(array $row): array
    {
        return [
            self::column($row, 'date'),
            self::column($row, 'event'),
            self::column($row, 'category'),
            self::column($row, 'user'),
            self::column($row, 'groupname'),
            self::column($row, 'comments'),
            self::column($row, 'user_notes'),
            self::column($row, 'patient_id'),
            self::column($row, 'success'),
            self::column($row, 'crt_user'),
            self::column($row, 'log_from'),
            self::column($row, 'menu_item_id'),
            self::column($row, 'ccda_doc_id'),
        ];
    }

    /**
     * @param array<mixed> $row
     * @return list<mixed>
     */
    private static function apiValues(array $row): array
    {
        return [
            self::column($row, 'api_log_id'),
            self::column($row, 'user_id'),
            self::column($row, 'client_id'),
            self::column($row, 'api_patient_id'),
            self::column($row, 'ip_address'),
            self::column($row, 'method'),
            self::column($row, 'request'),
            self::column($row, 'request_url'),
            self::column($row, 'request_body'),
            self::column($row, 'response'),
            self::column($row, 'created_time'),
        ];
    }

    /**
     * @param array<mixed> $row
     */
    private static function column(array $row, string $name): mixed
    {
        return $row[$name] ?? null;
    }

    private static function scalar(mixed $value): string
    {
        if (is_int($value) || is_float($value) || is_string($value)) {
            return (string) $value;
        }

        return '';
    }
}
