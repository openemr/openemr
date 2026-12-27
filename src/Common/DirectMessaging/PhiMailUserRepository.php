<?php

/**
 * Looks up the OpenEMR users that the phiMail receiver records as senders and owners.
 *
 * @package   OpenEMR
 * @author    EMR Direct <https://www.emrdirect.com/>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2013, 2021 EMR Direct <https://www.emrdirect.com/>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\DirectMessaging;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;

class PhiMailUserRepository
{
    public const PORTAL_USERNAME = 'portal-user';
    private const SERVICE_USERNAME = 'phimail-service';
    // Stands in for a service user that does not exist.
    private const DEFAULT_USER_ID = 1;

    /**
     * @throws SqlQueryException
     */
    public function findUsername(?int $userId): ?string
    {
        if ($userId === null) {
            return null;
        }
        $rows = QueryUtils::fetchRecordsNoLog('SELECT username FROM users WHERE id = ?', [$userId]);
        $username = $rows[0]['username'] ?? null;
        return is_string($username) ? $username : null;
    }

    /**
     * The ID of the phimail-service user.
     *
     * @throws SqlQueryException
     */
    public function serviceUserId(): int
    {
        return $this->userIdOrDefault(self::SERVICE_USERNAME);
    }

    /**
     * The ID of the portal-user user, which sends messages patients request.
     *
     * @throws SqlQueryException
     */
    public function portalUserId(): int
    {
        return $this->userIdOrDefault(self::PORTAL_USERNAME);
    }

    /**
     * @throws SqlQueryException
     */
    private function userIdOrDefault(string $username): int
    {
        $rows = QueryUtils::fetchRecordsNoLog('SELECT id FROM users WHERE username = ?', [$username]);
        $id = $rows[0]['id'] ?? null;
        return match (true) {
            is_int($id) => $id,
            is_string($id) && ctype_digit($id) => (int) $id,
            default => self::DEFAULT_USER_ID,
        };
    }
}
