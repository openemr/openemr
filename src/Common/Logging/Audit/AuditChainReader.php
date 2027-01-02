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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\OEGlobalsBag;

final class AuditChainReader
{
    private const int BATCH = 500;

    private const string SPAN_SQL = <<<'SQL'
        SELECT
            MIN(COALESCE(k.linked_after_log_id, c.log_id)) AS min_id,
            MAX(COALESCE(k.linked_after_log_id, c.log_id)) AS max_id
        FROM log_comment_encrypt c
        LEFT JOIN log_chain_link k ON k.log_id = c.log_id AND c.version = 7
        INNER JOIN log l ON l.id = c.log_id
        WHERE
            (
                c.version = 5
                OR (c.chain IS NOT NULL AND c.chain != '' AND c.version <> 7)
                OR k.log_id IS NOT NULL
            )
            AND ((l.date >= ? AND l.date <= ?) OR l.date IS NULL)
        SQL;

    private const string EARLIER_SQL = <<<'SQL'
        SELECT
            c.log_id,
            COALESCE(k.linked_after_log_id, c.log_id) AS link_pos,
            COALESCE(k.chain, c.chain) AS chain
        FROM log_comment_encrypt c
        LEFT JOIN log_chain_link k ON k.log_id = c.log_id AND c.version = 7
        INNER JOIN log l ON l.id = c.log_id
        WHERE
            (
                (c.chain IS NOT NULL AND c.chain != '' AND c.version <> 7)
                OR k.log_id IS NOT NULL
            )
            AND COALESCE(k.linked_after_log_id, c.log_id) < ?
        ORDER BY
            COALESCE(k.linked_after_log_id, c.log_id) DESC,
            COALESCE(k.id, 0) DESC,
            c.log_id DESC
        LIMIT 1
        SQL;

    /**
     * One page of the walk in (position, link id, log id) order. Each arm
     * picks at most one page of row ids from its own index: ordinary rows
     * by log_comment_encrypt.log_id, deferred links by
     * log_chain_link (linked_after_log_id, id). The log join stays inside
     * the arms so a deleted log row drops out before the page is cut. The
     * wide log and api_log columns are joined only for the chosen rows.
     */
    private const string WALK_SQL = <<<'SQL'
        SELECT
            p.log_id,
            p.link_pos,
            p.link_id,
            c.checksum,
            c.checksum_api,
            COALESCE(k.chain, c.chain) AS chain,
            l.date,
            l.event,
            l.category,
            l.user,
            l.groupname,
            l.comments,
            l.user_notes,
            l.patient_id,
            l.success,
            l.crt_user,
            l.log_from,
            l.menu_item_id,
            l.ccda_doc_id,
            a.log_id AS api_log_id,
            a.user_id,
            a.client_id,
            a.patient_id AS api_patient_id,
            a.ip_address,
            a.method,
            a.request,
            a.request_url,
            a.request_body,
            a.response,
            a.created_time
        FROM (
            (
                SELECT
                    oc.log_id,
                    oc.log_id AS link_pos,
                    0 AS link_id
                FROM log_comment_encrypt oc
                INNER JOIN log ol ON ol.id = oc.log_id
                WHERE
                    oc.chain IS NOT NULL
                    AND oc.chain != ''
                    AND oc.version <> 7
                    AND oc.log_id >= ?
                    AND oc.log_id <= ?
                    AND (oc.log_id > ? OR (oc.log_id = ? AND ? = 0 AND oc.log_id >= ?))
                ORDER BY oc.log_id ASC
                LIMIT 500
            )
            UNION ALL
            (
                SELECT
                    lk.log_id,
                    lk.linked_after_log_id AS link_pos,
                    lk.id AS link_id
                FROM log_chain_link lk
                INNER JOIN log_comment_encrypt lc
                    ON lc.log_id = lk.log_id AND lc.version = 7
                INNER JOIN log ll ON ll.id = lk.log_id
                WHERE
                    lk.linked_after_log_id >= ?
                    AND lk.linked_after_log_id <= ?
                    AND (
                        lk.linked_after_log_id > ?
                        OR (lk.linked_after_log_id = ? AND lk.id > ?)
                    )
                ORDER BY lk.linked_after_log_id ASC, lk.id ASC
                LIMIT 500
            )
            ORDER BY link_pos ASC, link_id ASC, log_id ASC
            LIMIT 500
        ) p
        INNER JOIN log_comment_encrypt c ON c.log_id = p.log_id
        LEFT JOIN log_chain_link k ON k.log_id = c.log_id AND c.version = 7
        INNER JOIN log l ON l.id = c.log_id
        LEFT JOIN api_log a ON a.log_id = c.log_id
        ORDER BY p.link_pos ASC, p.link_id ASC, p.log_id ASC
        SQL;

    private const string NEXT_SQL = <<<'SQL'
        SELECT
            c.log_id,
            c.checksum,
            c.checksum_api,
            COALESCE(k.chain, c.chain) AS chain,
            l.date,
            l.event,
            l.category,
            l.user,
            l.groupname,
            l.comments,
            l.user_notes,
            l.patient_id,
            l.success,
            l.crt_user,
            l.log_from,
            l.menu_item_id,
            l.ccda_doc_id,
            a.log_id AS api_log_id,
            a.user_id,
            a.client_id,
            a.patient_id AS api_patient_id,
            a.ip_address,
            a.method,
            a.request,
            a.request_url,
            a.request_body,
            a.response,
            a.created_time
        FROM log_comment_encrypt c
        LEFT JOIN log_chain_link k ON k.log_id = c.log_id AND c.version = 7
        INNER JOIN log l ON l.id = c.log_id
        LEFT JOIN api_log a ON a.log_id = c.log_id
        WHERE
            (
                (c.chain IS NOT NULL AND c.chain != '' AND c.version <> 7)
                OR k.log_id IS NOT NULL
            )
            AND COALESCE(k.linked_after_log_id, c.log_id) > ?
        ORDER BY
            COALESCE(k.linked_after_log_id, c.log_id) ASC,
            COALESCE(k.id, 0) ASC,
            c.log_id ASC
        LIMIT 1
        SQL;

    private const string BEFORE_SQL = <<<'SQL'
        SELECT
            c.log_id,
            COALESCE(k.linked_after_log_id, c.log_id) AS link_pos,
            c.checksum,
            c.checksum_api,
            COALESCE(k.chain, c.chain) AS chain,
            l.date,
            l.event,
            l.category,
            l.user,
            l.groupname,
            l.comments,
            l.user_notes,
            l.patient_id,
            l.success,
            l.crt_user,
            l.log_from,
            l.menu_item_id,
            l.ccda_doc_id,
            a.log_id AS api_log_id,
            a.user_id,
            a.client_id,
            a.patient_id AS api_patient_id,
            a.ip_address,
            a.method,
            a.request,
            a.request_url,
            a.request_body,
            a.response,
            a.created_time
        FROM log_comment_encrypt c
        LEFT JOIN log_chain_link k ON k.log_id = c.log_id AND c.version = 7
        INNER JOIN log l ON l.id = c.log_id
        LEFT JOIN api_log a ON a.log_id = c.log_id
        WHERE
            (
                (c.chain IS NOT NULL AND c.chain != '' AND c.version <> 7)
                OR k.log_id IS NOT NULL
            )
            AND l.date < ?
        ORDER BY
            COALESCE(k.linked_after_log_id, c.log_id) DESC,
            COALESCE(k.id, 0) DESC,
            c.log_id DESC
        LIMIT 1
        SQL;

    private const string AFTER_SQL = <<<'SQL'
        SELECT
            c.log_id,
            COALESCE(k.linked_after_log_id, c.log_id) AS link_pos,
            c.checksum,
            c.checksum_api,
            COALESCE(k.chain, c.chain) AS chain,
            l.date,
            l.event,
            l.category,
            l.user,
            l.groupname,
            l.comments,
            l.user_notes,
            l.patient_id,
            l.success,
            l.crt_user,
            l.log_from,
            l.menu_item_id,
            l.ccda_doc_id,
            a.log_id AS api_log_id,
            a.user_id,
            a.client_id,
            a.patient_id AS api_patient_id,
            a.ip_address,
            a.method,
            a.request,
            a.request_url,
            a.request_body,
            a.response,
            a.created_time
        FROM log_comment_encrypt c
        LEFT JOIN log_chain_link k ON k.log_id = c.log_id AND c.version = 7
        INNER JOIN log l ON l.id = c.log_id
        LEFT JOIN api_log a ON a.log_id = c.log_id
        WHERE
            (
                (c.chain IS NOT NULL AND c.chain != '' AND c.version <> 7)
                OR k.log_id IS NOT NULL
            )
            AND l.date > ?
        ORDER BY
            COALESCE(k.linked_after_log_id, c.log_id) ASC,
            COALESCE(k.id, 0) ASC,
            c.log_id ASC
        LIMIT 1
        SQL;

    private const string UNLINKED_SQL = <<<'SQL'
        SELECT
            MIN(l.id) AS log_id,
            COUNT(*) AS total
        FROM log l
        INNER JOIN log_comment_encrypt c ON c.log_id = l.id
        WHERE
            c.version = 6 AND (c.chain IS NULL OR c.chain = '')
            AND ((l.date >= ? AND l.date <= ?) OR l.date IS NULL)
        SQL;

    private const string DEFERRED_SQL = <<<'SQL'
        SELECT
            c.log_id,
            c.checksum,
            c.checksum_api,
            COALESCE(k.chain, c.chain) AS chain,
            l.date,
            l.event,
            l.category,
            l.user,
            l.groupname,
            l.comments,
            l.user_notes,
            l.patient_id,
            l.success,
            l.crt_user,
            l.log_from,
            l.menu_item_id,
            l.ccda_doc_id,
            a.log_id AS api_log_id,
            a.user_id,
            a.client_id,
            a.patient_id AS api_patient_id,
            a.ip_address,
            a.method,
            a.request,
            a.request_url,
            a.request_body,
            a.response,
            a.created_time
        FROM log_comment_encrypt c
        LEFT JOIN log_chain_link k ON k.log_id = c.log_id AND c.version = 7
        INNER JOIN log l ON l.id = c.log_id
        LEFT JOIN api_log a ON a.log_id = c.log_id
        WHERE
            c.version = 7 AND k.log_id IS NULL
            AND ((l.date >= ? AND l.date <= ?) OR l.date IS NULL)
            AND c.log_id > ?
        ORDER BY c.log_id ASC LIMIT 500
        SQL;

    /**
     * A chained row past the anchor. A deferred link sits at the anchor
     * position it was linked after, so it is compared by that position,
     * not by its own log id: a late link can carry a log id above the
     * anchor while the anchor already covers it.
     */
    private const string NEWER_SQL = <<<'SQL'
        SELECT c.log_id FROM log_comment_encrypt c
        WHERE (
            (c.chain IS NOT NULL AND c.chain <> '' AND c.version <> 7)
            OR (c.version = 5 AND (c.chain IS NULL OR c.chain = ''))
        )
        AND c.log_id > ?
        UNION ALL
        SELECT k.log_id FROM log_chain_link k
        INNER JOIN log_comment_encrypt c ON c.log_id = k.log_id AND c.version = 7
        WHERE k.linked_after_log_id > ?
        LIMIT 1
        SQL;

    private const string FIRST_SQL = <<<'SQL'
        SELECT MIN(log_id) AS min_id FROM log_comment_encrypt
        WHERE
            (chain IS NOT NULL AND chain <> '' AND version <> 7)
            OR (version = 5 AND (chain IS NULL OR chain = ''))
            OR (
                version = 7 AND EXISTS (
                    SELECT 1 FROM log_chain_link k
                    WHERE k.log_id = log_comment_encrypt.log_id
                )
            )
        SQL;

    private const string GAP_SQL = <<<'SQL'
        SELECT l.id AS log_id FROM log l
        LEFT JOIN log_comment_encrypt c ON c.log_id = l.id
        WHERE
            ((l.date >= ? AND l.date <= ?) OR l.date IS NULL)
            AND l.id >= ?
            AND (
                (c.version = 5 AND (c.chain IS NULL OR c.chain = ''))
                OR (
                    l.id >= ?
                    AND (
                        c.log_id IS NULL
                        OR (
                            (c.chain IS NULL OR c.chain = '')
                            AND (c.version IS NULL OR c.version <> 6)
                        )
                    )
                )
            )
        ORDER BY l.id ASC LIMIT 21
        SQL;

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
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        try {
            $conn = EventAuditLogger::auditConnection($siteDir);
        } catch (DbalException | \RuntimeException $failure) {
            ServiceContainer::getLogger()->error('Audit chain verification failed to open audit connection', ['exception' => $failure]);

            return ['failures' => [new AuditChainFailureItem(AuditChainFailure::Read)], 'anchored' => false];
        }

        try {
            return self::reportOnConnection($conn, $siteDir, $start, $end);
        } finally {
            $conn->close();
        }
    }

    /**
     * Read the tamper report on a given connection (normally the audit/non-audited
     * connection, whose session time zone matches the writer so TIMESTAMP columns
     * like api_log.created_time hash identically regardless of site time zone).
     *
     * @return array{failures: list<AuditChainFailureItem>, anchored: bool}
     */
    public static function reportOnConnection(Connection $conn, string $siteDir, string $start, string $end): array
    {
        try {
            $found = $conn->fetchAssociative("SHOW TABLES LIKE 'log_chain_anchor'");
        } catch (DbalException $failure) {
            return ['failures' => self::reported($failure), 'anchored' => false];
        }
        if (!is_array($found)) {
            return ['failures' => [new AuditChainFailureItem(AuditChainFailure::Upgrade)], 'anchored' => false];
        }

        $rows = new AuditChainConnectionRows($conn);
        $opened = !$conn->isTransactionActive();
        try {
            if (!$opened) {
                return self::checkSite($rows, $siteDir, $start, $end);
            }

            $conn->executeStatement(self::repeatableReadStatement());
            $conn->beginTransaction();
            try {
                $result = self::checkSite($rows, $siteDir, $start, $end);
                $conn->commit();

                return $result;
            } catch (\Throwable $failure) {
                if ($conn->isTransactionActive()) {
                    $conn->rollBack();
                }
                throw $failure;
            }
        } catch (DbalException | SqlQueryException $failure) {
            return ['failures' => self::reported($failure), 'anchored' => false];
        }
    }

    /**
     * Runs inside the report's transaction, so the key belongs to the
     * same epoch as the rows that are checked.
     *
     * @return array{failures: list<AuditChainFailureItem>, anchored: bool}
     */
    private static function checkSite(AuditChainRows $rows, string $siteDir, string $start, string $end): array
    {
        // A key change archives the new key before it commits and replaces
        // the key file after. Reading the file before the snapshot keeps the
        // first key, and currentKey() finds a later one in the archive.
        try {
            $key = AuditChainKey::fromSiteDirectory($siteDir, false)->value();
        } catch (\RuntimeException) {
            $key = '';
        }
        $rows->one('SELECT epoch_no FROM log_chain_epoch ORDER BY epoch_no DESC LIMIT 1', []);
        $key = self::currentKey($rows, $key, $siteDir);
        if ($key === '') {
            return ['failures' => [new AuditChainFailureItem(AuditChainFailure::Key)], 'anchored' => false];
        }

        return self::check($rows, $start, $end, $key, static fn (string $id): string => AuditChainKey::archived($siteDir, $id));
    }

    /**
     * Whether $key signed the link stored on $logId. Damage elsewhere in
     * the chain does not change the answer.
     */
    private const string ROW_BY_ID_SQL = <<<'SQL'
        SELECT
            c.log_id,
            COALESCE(k.linked_after_log_id, c.log_id) AS link_pos,
            COALESCE(k.id, 0) AS link_id,
            c.checksum,
            c.checksum_api,
            COALESCE(k.chain, c.chain) AS chain
        FROM log_comment_encrypt c
        LEFT JOIN log_chain_link k ON k.log_id = c.log_id AND c.version = 7
        WHERE
            c.log_id = ?
            AND (
                (c.chain IS NOT NULL AND c.chain != '' AND c.version <> 7)
                OR k.log_id IS NOT NULL
            )
        LIMIT 1
        SQL;

    private const string EARLIER_POS_SQL = <<<'SQL'
        SELECT
            c.log_id,
            COALESCE(k.chain, c.chain) AS chain
        FROM log_comment_encrypt c
        LEFT JOIN log_chain_link k ON k.log_id = c.log_id AND c.version = 7
        INNER JOIN log l ON l.id = c.log_id
        WHERE
            (
                (c.chain IS NOT NULL AND c.chain != '' AND c.version <> 7)
                OR k.log_id IS NOT NULL
            )
            AND (
                COALESCE(k.linked_after_log_id, c.log_id) < ?
                OR (
                    COALESCE(k.linked_after_log_id, c.log_id) = ?
                    AND (
                        COALESCE(k.id, 0) < ?
                        OR (COALESCE(k.id, 0) = ? AND c.log_id < ?)
                    )
                )
            )
        ORDER BY
            COALESCE(k.linked_after_log_id, c.log_id) DESC,
            COALESCE(k.id, 0) DESC,
            c.log_id DESC
        LIMIT 1
        SQL;

    public static function signedLink(AuditChainRows $rows, string $logId, string $key): bool
    {
        $row = $rows->one(self::ROW_BY_ID_SQL, [$logId]);
        if (!is_array($row)) {
            return false;
        }
        $pos = self::scalar($row['link_pos'] ?? null);
        $linkId = (int) self::scalar($row['link_id'] ?? null);
        $earlier = $rows->one(self::EARLIER_POS_SQL, [$pos, $pos, $linkId, $linkId, $logId]);
        $previous = is_array($earlier) ? self::scalar($earlier['chain'] ?? null) : '';
        $expected = AuditChain::link(
            $previous === '' ? AuditChain::genesis() : $previous,
            $logId,
            self::scalar($row['checksum'] ?? null),
            $key,
            self::scalar($row['checksum_api'] ?? null),
        );

        return hash_equals($expected, self::scalar($row['chain'] ?? null));
    }

    /**
     * A missing table or column is an upgrade. Any other SQL failure is a read error.
     *
     * Driver numbers are the exception code, or a standalone token in the
     * text. A number buried in an account name is not a missing table.
     */
    public static function kindForQueryFailure(SqlQueryException|DbalException $failure): AuditChainFailure
    {
        $code = $failure->getCode();
        if ($code === 1146 || $code === 1054) {
            return AuditChainFailure::Upgrade;
        }

        $sqlError = $failure instanceof SqlQueryException ? $failure->sqlError : '';
        $text = strtolower($sqlError . ' ' . $failure->getMessage());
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
    private static function reported(SqlQueryException|DbalException $failure): array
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
     * @param (\Closure(string): string)|null $lookup finds the key of an earlier epoch
     * @return array{failures: list<AuditChainFailureItem>, anchored: bool}
     */
    public static function reportFrom(AuditChainRows $rows, string $start, string $end, string $key, ?\Closure $lookup = null): array
    {
        return self::check($rows, $start, $end, $key, $lookup);
    }

    /**
     * The key that signed the anchor. A key change interrupted after its
     * commit leaves the new key only under its fingerprint.
     */
    public static function currentKey(AuditChainRows $rows, string $key, string $siteDir): string
    {
        if (!AuditChainKey::hasArchive($siteDir)) {
            return $key;
        }
        $latest = $rows->one('SELECT key_id, mac FROM log_chain_epoch ORDER BY epoch_no DESC LIMIT 1', []);
        if (!is_array($latest)) {
            return $key;
        }
        $keyId = self::scalar($latest['key_id'] ?? null);
        if ($key !== '' && AuditChainEpoch::keyId($key) === $keyId) {
            return $key;
        }
        $anchor = $rows->one('SELECT log_id, chain, mac FROM log_chain_anchor WHERE id = 1', []);
        $archived = AuditChainKey::archived($siteDir, $keyId);
        $valid = $archived !== '' && is_array($anchor) && AuditChain::anchorIsValid(
            self::scalar($anchor['log_id'] ?? null),
            self::scalar($anchor['chain'] ?? null),
            self::scalar($anchor['mac'] ?? null),
            AuditChain::anchorKey($archived, self::scalar($latest['mac'] ?? null)),
        );

        return $valid ? $archived : $key;
    }

    /**
     * Checks every link from $fromId through the newest one.
     *
     * @return list<AuditChainFailureItem>
     */
    public static function failuresSince(AuditChainRows $rows, string $fromId, string $key, AuditChainHistory $history): array
    {
        $checker = new AuditChainChecker($history->seed($history->indexAt($fromId)), $key, $history, $fromId);
        self::walkWindow($rows, $checker, $fromId, (string) PHP_INT_MAX);
        self::noteUnchainedRows($rows, $checker, '1000-01-01 00:00:00', '9999-12-31 23:59:59', $fromId);
        self::checkDeferredRows($rows, $checker, '1000-01-01 00:00:00', '9999-12-31 23:59:59', (string) ((int) $fromId - 1));

        return $checker->failures();
    }

    /**
     * @param (\Closure(string): string)|null $lookup
     * @return array{failures: list<AuditChainFailureItem>, anchored: bool}
     */
    private static function check(AuditChainRows $rows, string $start, string $end, string $key, ?\Closure $lookup = null): array
    {
        $history = AuditChainHistory::load($rows, $key, $lookup ?? static fn (string $id): string => '');

        // The date window picks the first and last log id to report. The walk
        // then includes every link between those ids. A row whose date falls
        // outside the window can still sit between them, and dropping it
        // would look like a break in the chain. A chain row whose version
        // was lowered still belongs in that window. Rows from before the
        // chain have no chain value, so they stay out.
        $span = $rows->one(self::SPAN_SQL, [$start, $end]);

        $minId = self::scalar(is_array($span) ? ($span['min_id'] ?? null) : null);
        $maxId = self::scalar(is_array($span) ? ($span['max_id'] ?? null) : null);
        if ($minId !== '' && $maxId !== '') {
            $checker = self::checkerFrom($rows, $minId, $key, $history);
            $walkFinished = self::walkWindow($rows, $checker, $minId, $maxId);
            if ($walkFinished) {
                self::verifyNextChainedRow($rows, $checker, $maxId);
            }
        } else {
            [$checker, $walkFinished] = self::linkAcrossEmptyWindow($rows, $start, $end, $key, $history);
        }

        self::noteUnchainedRows($rows, $checker, $start, $end);
        $deferred = self::checkDeferredRows($rows, $checker, $start, $end);

        $failures = [...$history->problems, ...self::epochFindings($rows, $history, $checker, $start, $end, $minId), ...$checker->failures()];
        if ($deferred !== null) {
            $failures[] = $deferred;
        }
        $unlinked = $rows->one(self::UNLINKED_SQL, [$start, $end]);
        $unlinkedId = self::scalar(is_array($unlinked) ? ($unlinked['log_id'] ?? null) : null);
        if ($unlinkedId !== '') {
            $total = self::scalar(is_array($unlinked) ? ($unlinked['total'] ?? null) : null);
            $failures[] = new AuditChainFailureItem(AuditChainFailure::Checksum, $unlinkedId, max(1, (int) $total));
        }

        // The key and a signed anchor are created together, so a key
        // without a valid anchor is always a finding.
        $broken = [
            'failures' => [...$failures, new AuditChainFailureItem(AuditChainFailure::Anchor)],
            'anchored' => false,
        ];
        $anchor = $rows->one('SELECT log_id, chain, mac FROM log_chain_anchor WHERE id = 1', []);
        if (!is_array($anchor)) {
            return $broken;
        }
        $anchorLogId = self::scalar($anchor['log_id'] ?? null);
        $anchorChain = self::scalar($anchor['chain'] ?? null);
        $anchorKey = AuditChain::anchorKey($key, $history->latest()->mac ?? '');
        if (!AuditChain::anchorIsValid($anchorLogId, $anchorChain, self::scalar($anchor['mac'] ?? null), $anchorKey)) {
            return $broken;
        }
        if (is_array($rows->one(self::NEWER_SQL, [$anchorLogId, $anchorLogId]))) {
            return $broken;
        }
        if ($anchorLogId === '0') {
            return ['failures' => $failures, 'anchored' => false];
        }

        $stored = $rows->one(
            "SELECT CASE WHEN c.version = 7 THEN k.chain ELSE c.chain END AS chain FROM log_comment_encrypt c LEFT JOIN log_chain_link k ON k.log_id = c.log_id AND c.version = 7 INNER JOIN log l ON l.id = c.log_id WHERE ((k.log_id IS NULL AND c.log_id = ? AND c.chain IS NOT NULL AND c.chain <> '' AND c.version <> 7) OR (k.log_id IS NOT NULL AND k.linked_after_log_id = ?)) ORDER BY COALESCE(k.id, 0) DESC, c.log_id DESC LIMIT 1",
            [$anchorLogId, $anchorLogId],
        );
        $storedChain = is_array($stored) ? ($stored['chain'] ?? null) : null;
        if (AuditChainChecker::anchorDeleted($anchorLogId, $anchorChain, is_string($storedChain) ? $storedChain : null)) {
            return $broken;
        }

        return ['failures' => $failures, 'anchored' => $walkFinished];
    }

    /**
     * The window is read in pages so a long range does not load every
     * API body at once. The checker carries the link from one page to
     * the next. A source that ignores the limit stops once the cursor
     * does not move, and that stop is an unfinished walk.
     */
    private static function walkWindow(AuditChainRows $rows, AuditChainChecker $checker, string $minId, string $maxId): bool
    {
        $cursorPos = $minId;
        $cursorLink = 0;
        $cursorId = '0';
        $guard = 0;
        while ($guard < 100000) {
            $guard++;
            $batch = $rows->many(self::WALK_SQL, [
                $cursorPos, $maxId, $cursorPos, $cursorPos, $cursorLink, $cursorId,
                $cursorPos, $maxId, $cursorPos, $cursorPos, $cursorLink,
            ]);
            if ($batch === []) {
                return true;
            }
            $lastPos = $cursorPos;
            $lastLink = $cursorLink;
            $lastId = $cursorId;
            foreach ($batch as $row) {
                self::addRow($checker, $row);
                $id = self::scalar(self::column($row, 'log_id'));
                $pos = self::scalar(self::column($row, 'link_pos'));
                $linkId = (int) self::scalar(self::column($row, 'link_id'));
                if ($id !== '') {
                    $lastPos = $pos !== '' ? $pos : $id;
                    $lastLink = $linkId;
                    $lastId = $id;
                }
            }
            if (count($batch) < self::BATCH) {
                return true;
            }
            $advanced = (int) $lastPos > (int) $cursorPos
                || ($lastPos === $cursorPos && ($lastLink > $cursorLink || ($lastLink === $cursorLink && (int) $lastId > (int) $cursorId)));
            if (!$advanced) {
                $checker->unfinished();
                return false;
            }
            $cursorPos = $lastPos;
            $cursorLink = $lastLink;
            $cursorId = (string) ((int) $lastId + 1);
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
    private static function linkAcrossEmptyWindow(AuditChainRows $rows, string $start, string $end, string $key, AuditChainHistory $history): array
    {
        $before = $rows->one(self::BEFORE_SQL, [$start]);
        $after = $rows->one(self::AFTER_SQL, [$end]);
        $beforePos = is_array($before) ? self::scalar($before['link_pos'] ?? $before['log_id'] ?? null) : '';
        $afterPos = is_array($after) ? self::scalar($after['link_pos'] ?? $after['log_id'] ?? null) : '';
        if ($beforePos !== '' && $afterPos !== '') {
            $low = $beforePos;
            $high = $afterPos;
            if (self::idIsAfter($low, $high)) {
                $low = $afterPos;
                $high = $beforePos;
            }
            $checker = self::checkerFrom($rows, $low, $key, $history);
            $complete = self::walkWindow($rows, $checker, $low, $high);
            if ($complete) {
                self::verifyNextChainedRow($rows, $checker, $high);
            }

            return [$checker, $complete];
        }

        $boundPos = $beforePos !== '' ? $beforePos : $afterPos;
        if ($boundPos === '') {
            return [new AuditChainChecker(AuditChain::genesis(), $key, $history->isEmpty() ? null : $history), true];
        }
        $checker = self::checkerFrom($rows, $boundPos, $key, $history);
        $complete = self::walkWindow($rows, $checker, $boundPos, $boundPos);
        if ($complete) {
            self::verifyNextChainedRow($rows, $checker, $boundPos);
        }

        return [$checker, $complete];
    }

    /**
     * Check the immediate chained successor after $afterLogId so deletions
     * across out-of-order timestamps (e.g. DST fall-back) or past a single
     * boundary row still trigger a chain break.
     */
    private static function verifyNextChainedRow(AuditChainRows $rows, AuditChainChecker $checker, string $afterLogId): void
    {
        $next = $rows->one(self::NEXT_SQL, [$afterLogId]);
        if (is_array($next)) {
            self::addRow($checker, $next);
        }
    }

    /**
     * A log row at or after the first chained id, with no chain of its own,
     * is a row the chain walk would not see. Version 6 is a checksum stored
     * with no chain link, so that row is not one of these.
     */
    private static function noteUnchainedRows(AuditChainRows $rows, AuditChainChecker $checker, string $start, string $end, string $since = ''): void
    {
        $first = $rows->one(self::FIRST_SQL, []);
        $firstId = self::scalar(is_array($first) ? ($first['min_id'] ?? null) : null);
        if ($since !== '' && $firstId !== '' && self::idIsAfter($since, $firstId)) {
            $firstId = $since;
        }
        // With no link at all, only version 5 rows can be gaps.
        // The outer bound also keeps a cleared version 5 row of a closed epoch out.
        $gaps = $rows->many(self::GAP_SQL, [$start, $end, $since === '' ? '0' : $since, $firstId === '' ? null : $firstId]);
        foreach ($gaps as $gap) {
            $checker->add(self::scalar($gap['log_id'] ?? null), '', null);
        }
    }

    /**
     * Rows stored while the chain was busy and not linked yet. Each seal
     * and its content are checked, and the rows are counted together.
     */
    private static function checkDeferredRows(AuditChainRows $rows, AuditChainChecker $checker, string $start, string $end, string $cursor = '-1'): ?AuditChainFailureItem
    {
        $firstId = '';
        $count = 0;
        do {
            $batch = $rows->many(self::DEFERRED_SQL, [$start, $end, $cursor]);
            foreach ($batch as $row) {
                $logId = self::scalar(self::column($row, 'log_id'));
                if ($count === 0) {
                    $firstId = $logId;
                }
                $count++;
                self::checkContent($checker, $row, $logId);
                $checker->checkDeferred(
                    $logId,
                    self::scalar(self::column($row, 'checksum')),
                    self::scalar(self::column($row, 'chain')),
                    self::scalar(self::column($row, 'checksum_api')),
                );
                $cursor = $logId;
            }
        } while (count($batch) === self::BATCH);

        return $count === 0 ? null : new AuditChainFailureItem(AuditChainFailure::Deferred, $firstId, $count);
    }

    private static function checkerFrom(AuditChainRows $rows, string $logId, string $key, AuditChainHistory $history): AuditChainChecker
    {
        $earlier = $rows->one(self::EARLIER_SQL, [$logId]);
        $earlierChain = is_array($earlier) ? ($earlier['chain'] ?? null) : null;
        $earlierId = is_array($earlier) ? self::scalar($earlier['log_id'] ?? null) : '';
        $previous = is_string($earlierChain) && $earlierChain !== '' ? $earlierChain : AuditChain::genesis();

        return new AuditChainChecker($previous, $key, $history->isEmpty() ? null : $history, $earlierId);
    }

    /**
     * Every restart is shown on every report. It counts against the
     * result when the range reaches back to it or before it. A rotation is
     * shown when it happened in the range or the walk crossed it.
     *
     * @return list<AuditChainFailureItem>
     */
    private static function epochFindings(AuditChainRows $rows, AuditChainHistory $history, AuditChainChecker $checker, string $start, string $end, string $minId): array
    {
        $findings = [];
        $first = $checker->firstSeen();
        $last = $checker->lastSeen();
        foreach ($history->epochs as $index => $epoch) {
            $walked = $first !== '' && $history->indexAt($first) <= $index && $history->indexAt($last) > $index;
            $reaches = $start <= $epoch->createdAt || ($minId !== '' && !self::idIsAfter($minId, $epoch->afterLogId));
            if ($epoch->kind === AuditChainEpochKind::Restart) {
                $kind = $reaches ? AuditChainFailure::Restart : AuditChainFailure::EarlierRestart;
                $findings[] = new AuditChainFailureItem($kind, $epoch->afterLogId, 0, $epoch);
            } elseif ($walked || ($start <= $epoch->createdAt && $epoch->createdAt <= $end)) {
                $findings[] = new AuditChainFailureItem(AuditChainFailure::Rotation, $epoch->afterLogId, 0, $epoch);
            }
            if ($epoch->kind === AuditChainEpochKind::Rotation && !self::closedTailIntact($rows, $epoch)) {
                $findings[] = new AuditChainFailureItem(AuditChainFailure::Epoch, $epoch->afterLogId);
            } elseif (($reaches || $walked) && $history->key($index) === '' && !$history->closedEpochUnchanged($rows, $index)) {
                $findings[] = new AuditChainFailureItem(AuditChainFailure::Epoch, $epoch->afterLogId);
            }
        }

        return $findings;
    }

    /**
     * The closing record of a rotation is the anchor of the epoch it closed.
     */
    private static function closedTailIntact(AuditChainRows $rows, AuditChainEpoch $epoch): bool
    {
        $next = (string) ((int) $epoch->afterLogId + 1);
        $last = $rows->one(self::EARLIER_SQL, [$next]);
        $lastPos = is_array($last) ? self::scalar($last['link_pos'] ?? $last['log_id'] ?? null) : '0';
        $lastChain = is_array($last) ? self::scalar($last['chain'] ?? null) : '';

        return $lastPos === $epoch->previousLogId && $lastChain === $epoch->previousChain;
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
        $storedApi = is_string($checksumApi) ? $checksumApi : '';
        self::checkContent($checker, $row, $logId);
        $checker->add(
            $logId,
            $stored,
            is_string($chain) ? $chain : null,
            $storedApi,
        );
    }

    /**
     * @param array<mixed> $row
     */
    private static function checkContent(AuditChainChecker $checker, array $row, string $logId): void
    {
        $stored = self::scalar(self::column($row, 'checksum'));
        if ($stored !== '' && !AuditChain::acceptsStored($stored, self::logValues($row))) {
            $checker->rejectContent($logId);
        }
        $storedApi = self::scalar(self::column($row, 'checksum_api'));
        if ($storedApi !== '' && !AuditChain::acceptsStored($storedApi, self::apiValues($row))) {
            $checker->rejectContent($logId);
        }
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
