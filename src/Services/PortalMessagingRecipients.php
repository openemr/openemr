<?php

/**
 * Decides which staff a portal patient may send a secure message to.
 *
 * The compose page offers this list and handle_note.php enforces it, so the two can't differ.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use OpenEMR\Common\Database\QueryUtils;

final readonly class PortalMessagingRecipients
{
    /**
     * Active portal users, or the first user when there are none.
     *
     * Mailboxes are found by login, so staff who share one with a patient are left out: the
     * patient could read the message.
     *
     * @return list<array{userid: string, username: string}> the login name and the display name
     */
    public function offeredStaff(): array
    {
        $staff = $this->staffRows(<<<'SQL'
        SELECT
            username AS userid,
            CONCAT(fname, ' ', lname) AS username
        FROM users
        WHERE
            active = 1
            AND portal_user = 1
            AND NOT EXISTS (
                SELECT 1
                FROM patient_access_onsite
                WHERE portal_username = users.username
            )
        SQL);
        if ($staff !== []) {
            return $staff;
        }

        return $this->staffRows(<<<'SQL'
        SELECT
            username AS userid,
            CONCAT(fname, ' ', lname) AS username
        FROM users
        WHERE
            id = 1
            AND NOT EXISTS (
                SELECT 1
                FROM patient_access_onsite
                WHERE portal_username = users.username
            )
        SQL);
    }

    /**
     * @return ?string the recipient's login name, or null when the patient may not write to them
     */
    public function findForNewMessage(string $recipientId): ?string
    {
        return in_array($recipientId, array_column($this->offeredStaff(), 'userid'), true) ? $recipientId : null;
    }

    /**
     * A reply may also go to staff the portal doesn't offer, if they have written to the patient.
     *
     * @return ?string the recipient's login name, or null when the patient may not write to them
     */
    public function findForReply(string $recipientId, string $patientUsername): ?string
    {
        return $this->findForNewMessage($recipientId) ?? $this->findStaffWhoWroteTo($patientUsername, $recipientId);
    }

    /**
     * Patients post `sender_id`, so `user`, the login that sent the message, must match too.
     * Messages record only logins, so if a patient has the same login as the staff member, nothing
     * shows which of them wrote, and either could read the reply. Those replies are refused.
     */
    private function findStaffWhoWroteTo(string $patientUsername, string $staffUsername): ?string
    {
        if ($staffUsername === '') {
            return null;
        }

        $username = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT username
            FROM users
            WHERE
                username = ?
                AND EXISTS (
                    SELECT 1
                    FROM onsite_mail
                    WHERE owner = ? AND sender_id = ? AND user = ?
                )
                AND NOT EXISTS (
                    SELECT 1
                    FROM patient_access_onsite
                    WHERE portal_username = ?
                )
            SQL,
            'username',
            [$staffUsername, $patientUsername, $staffUsername, $staffUsername, $staffUsername]
        );

        return is_string($username) ? $username : null;
    }

    /**
     * @return list<array{userid: string, username: string}>
     */
    private function staffRows(string $sql): array
    {
        $staff = [];
        foreach (QueryUtils::fetchRecords($sql) as $row) {
            $userid = $row['userid'] ?? null;
            $username = $row['username'] ?? null;
            // Address book entries have no login name, so nobody could read the message.
            if (is_string($userid) && $userid !== '') {
                $staff[] = ['userid' => $userid, 'username' => is_string($username) ? $username : ''];
            }
        }

        return $staff;
    }
}
