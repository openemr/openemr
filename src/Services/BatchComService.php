<?php

/**
 * BatchComService: validation, email registration and CSV download for the BatchCom
 * patient-subset tool (moved here from interface/batchcom/batchcom.inc.php).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Andres Paglayan <andres@paglayan.com>
 * @author    Jason 'Toolbox' Oettinger <jason@oettinger.email>
 * @copyright Copyright (c) 2005 Andres Paglayan <andres@paglayan.com>
 * @copyright Copyright (c) 2017 Jason 'Toolbox' Oettinger <jason@oettinger.email>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use ADORecordSet;
use Composer\Pcre\Preg;
use OpenEMR\BC\Utilities;
use OpenEMR\Common\Database\QueryUtils;
use Symfony\Component\HttpFoundation\Response;

class BatchComService extends BaseService
{
    public const TABLE_NAME = 'batchcom';

    /**
     * Binds the service to the batchcom table; the methods below are static.
     */
    public function __construct()
    {
        parent::__construct(self::TABLE_NAME);
    }

    /**
     * Whether $date is an acceptable BatchCom date filter: empty (no filter) or a real
     * Y-m-d date with a year after 1900.
     *
     * Moved from interface/batchcom/batchcom.inc.php (check_date_format).
     */
    public static function checkDateFormat(mixed $date): bool
    {
        if (Utilities::isDateEmpty($date)) {
            return true;
        }
        if (!is_scalar($date)) {
            return false;
        }
        $ymd = explode('-', (string) $date);
        return count($ymd) === 3
            && (int) $ymd[0] > 1900
            && checkdate((int) $ymd[1], (int) $ymd[2], (int) $ymd[0]);
    }

    /**
     * Whether $age is an acceptable BatchCom age filter: empty (no filter) or digits only,
     * ignoring surrounding whitespace.
     *
     * Moved from interface/batchcom/batchcom.inc.php (check_age).
     */
    public static function checkAge(mixed $age): bool
    {
        if ($age === null) {
            return true;
        }
        if (!is_scalar($age)) {
            return false;
        }
        $age = trim((string) $age);
        return $age === '' || Preg::isMatch('/^([0-9]+)$/', $age);
    }

    /**
     * Whether $select is one of $choices, compared strictly, so the string '1' does not
     * match the integer 1 and associative choices are searched by value, not by key.
     *
     * Moved from interface/batchcom/batchcom.inc.php (check_select).
     *
     * @param array<mixed> $choices
     */
    public static function checkSelect(mixed $select, array $choices): bool
    {
        return in_array($select, $choices, true);
    }

    /**
     * The keyword that joins the next condition to a query under construction: 'WHERE '
     * when nothing has been added yet ($and empty), 'AND ' otherwise.
     *
     * Moved from interface/batchcom/batchcom.inc.php (where_or_and).
     */
    public static function whereOrAnd(mixed $and): string
    {
        return in_array($and, ['', null, false], true) ? 'WHERE ' : 'AND ';
    }

    /**
     * Records a sent BatchCom email in the batchcom table. A database error throws
     * instead of ending the request the way the legacy sqlStatement() call did, and the
     * placeholder SQL is no longer echoed to the page.
     *
     * Moved from interface/batchcom/batchcom.inc.php (register_email).
     */
    public static function registerEmail(
        mixed $patientId,
        mixed $sentBy,
        mixed $msgType,
        mixed $msgSubject,
        mixed $msgText
    ): void {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO batchcom SET patient_id=?, sent_by=?,"
            . " msg_type=?, msg_subject=?,"
            . " msg_text=?, msg_date_sent=NOW()",
            [$patientId, $sentBy, $msgType, $msgSubject, $msgText]
        );
    }

    /**
     * The CSV download for a BatchCom result set, as a Response the caller sends:
     * header keys from the first row, then each row's values, every cell csvEscape()d.
     * An empty result set downloads an empty file, as before.
     *
     * Moved from interface/batchcom/batchcom.inc.php (generate_csv), which sent the
     * headers, printed the file and exited; the deprecated shim still does that.
     */
    public static function generateCsv(ADORecordSet|false $sqlResult): Response
    {
        $filename = 'CSVdata-' . date('Y-m-d:H:i:s') . '.csv';
        return new Response(self::buildCsv(self::rowsFromResultSet($sqlResult)), Response::HTTP_OK, [
            'Pragma' => 'private',
            'Cache-Control' => 'private, must-revalidate',
            'Content-Type' => 'text/comma-separated-values',
            'Content-Disposition' => 'attachment; filename=' . $filename,
        ]);
    }

    /**
     * Each row of a result set as it is fetched, so serialising a large result set
     * never retains every row at once.
     *
     * @return \Generator<int, array<array-key, mixed>>
     */
    private static function rowsFromResultSet(ADORecordSet|false $sqlResult): \Generator
    {
        while (($row = QueryUtils::fetchArrayFromResultSet($sqlResult)) !== false) {
            yield $row;
        }
    }

    /**
     * Serialises rows as the BatchCom CSV body: the first row's keys as the header line,
     * then one line of values per row, every cell csvEscape()d. No rows, no output.
     *
     * @param iterable<array<array-key, mixed>> $rows
     */
    public static function buildCsv(iterable $rows): string
    {
        $file = '';
        $headerWritten = false;
        foreach ($rows as $row) {
            if (!$headerWritten) {
                $headerWritten = true;
                $file .= implode(',', array_map(self::escapeCell(...), array_keys($row))) . "\n";
            }
            $file .= implode(',', array_map(self::escapeCell(...), array_values($row))) . "\n";
        }
        return $file;
    }

    /**
     * One CSV cell: csvEscape() of the value's string form, with null and non-scalar
     * values (which a database row does not hold) becoming an empty cell.
     */
    private static function escapeCell(mixed $value): string
    {
        return csvEscape(is_scalar($value) ? (string) $value : '');
    }
}
