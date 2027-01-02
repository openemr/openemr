<?php

/**
 * Checks if a user is in the breakglass (emergency access) group
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @copyright Copyright (c) 2026 Eric Stern
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging;

use Doctrine\DBAL\Connection;

class BreakglassChecker implements BreakglassCheckerInterface
{
    /**
     * Memoized results keyed by username
     *
     * @var array<string, bool>
     */
    private array $cache = [];

    /**
     * CRITICAL: The connection must be separate from the main application
     * connection. If it shares the audited connection, you will create a
     * dependency cycle when this is used as DBAL middleware - the audit
     * system needs to query the database, but the database connection setup
     * would depend on the audit system.
     */
    /**
     * @param null|\Closure(): Connection $fallback opened with the application
     *        account only when the dedicated account cannot connect
     */
    public function __construct(
        private Connection $conn,
        private ?\Closure $fallback = null,
    ) {
    }

    public function isBreakglassUser(string $username): bool
    {
        if ($username === '') {
            return false;
        }

        if (array_key_exists($username, $this->cache)) {
            return $this->cache[$username];
        }

        $sql = <<<'SQL'
            SELECT 1
            FROM gacl_aro aro
            JOIN gacl_groups_aro_map map ON aro.id = map.aro_id
            JOIN gacl_aro_groups grp ON map.group_id = grp.id
            WHERE
                grp.value = ?
                AND CAST(aro.value AS BINARY) = ?
            SQL;

        try {
            $result = $this->conn->fetchOne($sql, ['breakglass', $username]);
        } catch (\Doctrine\DBAL\Exception $failure) {
            if ($this->fallback === null || !Audit\LogTablesSink::isConnectFailure($failure)) {
                throw $failure;
            }
            \OpenEMR\BC\ServiceContainer::getLogger()->error('The audit database account could not be used', [
                'exception' => $failure::class,
                'code' => $failure->getCode(),
            ]);
            $this->conn = ($this->fallback)();
            $this->fallback = null;
            $result = $this->conn->fetchOne($sql, ['breakglass', $username]);
        }
        $this->cache[$username] = $result !== false;

        return $this->cache[$username];
    }
}
