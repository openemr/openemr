<?php

/**
 * ONoteService
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Matthew Vita <matthewvita48@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2017 Matthew Vita <matthewvita48@gmail.com>
 * @copyright Copyright (c) 2024 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;

class ONoteService
{
    /**
     * Default constructor.
     */
    public function __construct()
    {
    }

    /**
     * Creates a new office note.
     *
     * @param  string $body The text of the office note.
     * @return int The id of the newly inserted office note.
     * @throws \OpenEMR\Common\Database\SqlQueryException On database error from the underlying insert.
     */
    public function add($body)
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        return QueryUtils::sqlInsert("INSERT INTO `onotes` (`date`, `body`, `user`, `groupname`, `activity`) VALUES (NOW(), ?, ?, ?, 1)", [$body, $session->get("authUser"), $session->get('authProvider')]);
    }

    /**
     * Toggles an office note to be enabled.
     *
     * @param  int|string $id The office note id.
     * @return void
     * @throws \OpenEMR\Common\Database\SqlQueryException On database error from the underlying update.
     */
    public function enableNoteById($id)
    {
        QueryUtils::sqlStatementThrowException("UPDATE `onotes` SET `activity` = 1 WHERE `id` = ?", [$id]);
    }

    /**
     * Toggles an office note to be disabled.
     *
     * @param  int|string $id The office note id.
     * @return void
     * @throws \OpenEMR\Common\Database\SqlQueryException On database error from the underlying update.
     */
    public function disableNoteById($id)
    {
        QueryUtils::sqlStatementThrowException("UPDATE `onotes` SET `activity` = 0 WHERE `id` = ?", [$id]);
    }

    public function updateNoteById($id, $body)
    {
        QueryUtils::sqlStatementThrowException("UPDATE `onotes` SET `body` = ? WHERE `id` = ?", [$body, $id]);
    }

    public function deleteNoteById($id)
    {
        QueryUtils::sqlStatementThrowException("DELETE FROM `onotes` WHERE `id` = ?", [$id]);
    }

    /**
     * Get office notes with filters.
     *
     * @param $activity -1/0/1 to indicate filtered notes.
     * @param $offset   The start index for pagination.
     * @param $limit    The limit for pagination.
     * @return list<array{id: string, date: ?string, body: ?string, user: ?string, groupname: ?string, activity: int|string|null}>
     */
    public function getNotes($activity, $offset, $limit)
    {
        $limitInt = is_numeric($limit) ? (int) $limit : 0;
        $offsetInt = is_numeric($offset) ? (int) $offset : 0;
        if (($activity == 0) || ($activity == 1)) {
            $rows = QueryUtils::fetchRecords("SELECT * FROM `onotes` WHERE `activity` = ? ORDER BY `date` DESC LIMIT ? OFFSET ?", [$activity, $limitInt, $offsetInt]);
        } else {
            $rows = QueryUtils::fetchRecords("SELECT * FROM `onotes` ORDER BY `date` DESC LIMIT ? OFFSET ?", [$limitInt, $offsetInt]);
        }

        return array_map(static function (array $row): array {
            if (
                (!is_int($row['id']) && !is_string($row['id']))
                || ($row['date'] !== null && !is_string($row['date']))
                || ($row['body'] !== null && !is_string($row['body']))
                || ($row['user'] !== null && !is_string($row['user']))
                || ($row['groupname'] !== null && !is_string($row['groupname']))
                || ($row['activity'] !== null && !is_int($row['activity']) && !is_string($row['activity']))
            ) {
                throw new \UnexpectedValueException('Unexpected office note row');
            }
            if (is_int($row['id'])) {
                $row['id'] = (string) $row['id'];
            }
            return $row;
        }, $rows);
    }

    public function countNotes($active)
    {
        $row = QueryUtils::querySingleRow("SELECT COUNT(*) AS cnt FROM onotes WHERE activity = ? OR ? = -1", [$active, $active]);
        return $row['cnt'] ?? 0;
    }
}
