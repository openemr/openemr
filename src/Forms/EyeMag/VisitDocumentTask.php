<?php

/**
 * The form_taskman rows behind the eye exam's saved report and faxes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\EyeMag;

use OpenEMR\Common\Database\QueryUtils;

/**
 * A visit can have a saved PDF report and a fax for the same person, e.g. when the
 * visit's provider is also the patient's PCP or referring doctor. They are separate
 * documents, so a task of one kind never stands in for the other.
 *
 * Ids are taken as the request or the patient's row gives them.
 */
final class VisitDocumentTask
{
    private const REPORT = 'Report';

    /**
     * The task already made for this kind of document, if any.
     *
     * @return ?array<mixed>
     */
    public static function find(mixed $fromId, mixed $toId, mixed $pid, mixed $encounter, mixed $docType): ?array
    {
        $sql = <<<'SQL'
        SELECT *
        FROM form_taskman
        WHERE
            FROM_ID = ?
            AND TO_ID = ?
            AND PATIENT_ID = ?
            AND ENC_ID = ?
            AND (DOC_TYPE <=> 'Report') = ?
        SQL;
        $row = QueryUtils::querySingleRow($sql, [$fromId, $toId, $pid, $encounter, self::isReport($docType)]);

        return is_array($row) ? $row : null;
    }

    /**
     * Remove the task for this kind of document, so it can be made again.
     */
    public static function delete(mixed $fromId, mixed $toId, mixed $pid, mixed $encounter, mixed $docType): void
    {
        $sql = <<<'SQL'
        DELETE FROM form_taskman
        WHERE
            FROM_ID = ?
            AND TO_ID = ?
            AND PATIENT_ID = ?
            AND ENC_ID = ?
            AND (DOC_TYPE <=> 'Report') = ?
        SQL;
        QueryUtils::sqlStatementThrowException($sql, [$fromId, $toId, $pid, $encounter, self::isReport($docType)]);
    }

    /**
     * The latest fax of this visit to this person, whoever sent it, if any.
     *
     * @return ?array<mixed>
     */
    public static function findFax(mixed $toId, mixed $pid, mixed $encounter): ?array
    {
        $sql = <<<'SQL'
        SELECT *
        FROM form_taskman
        WHERE
            TO_ID = ?
            AND PATIENT_ID = ?
            AND ENC_ID = ?
            AND NOT (DOC_TYPE <=> 'Report')
        ORDER BY ID DESC
        LIMIT 1
        SQL;
        $row = QueryUtils::querySingleRow($sql, [$toId, $pid, $encounter]);

        return is_array($row) ? $row : null;
    }

    private static function isReport(mixed $docType): int
    {
        return $docType === self::REPORT ? 1 : 0;
    }
}
