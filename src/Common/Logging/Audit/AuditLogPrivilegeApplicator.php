<?php

/**
 * Installs the triggers that keep an audit row from being changed.
 *
 * A failure is reported and does not stop the upgrade. The application
 * also refuses those statements when the triggers are missing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

use Composer\Pcre\Preg;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;

final class AuditLogPrivilegeApplicator
{
    public static function ensure(): string
    {
        $locked = false;
        try {
            $row = QueryUtils::querySingleRow(
                "SELECT GET_LOCK(CONCAT('openemr_audit_triggers', MD5(DATABASE())), 10) AS locked",
                [],
                false,
            );
            $got = is_array($row) ? ($row['locked'] ?? null) : null;
            $locked = $got === 1 || $got === '1';
            if (!$locked) {
                return 'Audit table protections were not changed.';
            }

            return self::apply();
        } catch (SqlQueryException $failure) {
            ServiceContainer::getLogger()->error('Audit triggers were not installed', [
                'exception' => $failure,
            ]);

            return 'Audit table protections were not changed.';
        } finally {
            if ($locked) {
                try {
                    QueryUtils::sqlStatementThrowException(
                        "SELECT RELEASE_LOCK(CONCAT('openemr_audit_triggers', MD5(DATABASE())))",
                        [],
                        true,
                    );
                } catch (SqlQueryException) {
                    // The upgrade already has its result.
                }
            }
        }
    }

    private static function apply(): string
    {
        $known = [];
        foreach (['log', 'log_comment_encrypt', 'log_chain_anchor'] as $table) {
            $present = self::tablePresent($table);
            if ($present === null) {
                return 'Audit table protections were not changed.';
            }
            if ($present) {
                $known[] = $table;
            }
        }
        $triggers = self::run(self::missingTriggers(
            AuditLogGrantPlan::triggersForKnownTables(AuditLogGrantPlan::triggerStatements(), $known),
        ));
        if ($triggers === 0) {
            return 'Audit rows reject updates and deletes.';
        }

        return $triggers . ' audit trigger statements could not be installed.'
            . ' If binary logging is on, set log_bin_trust_function_creators=1 and run the upgrade again.';
    }

    /**
     * Null means the catalog could not be read. False means the table is absent.
     */
    private static function tablePresent(string $table): ?bool
    {
        try {
            $row = QueryUtils::querySingleRow(
                'SELECT 1 AS present FROM information_schema.TABLES'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table],
                false,
            );
        } catch (SqlQueryException $failure) {
            ServiceContainer::getLogger()->error('The audit table catalog could not be read', [
                'table' => $table,
                'exception' => $failure,
            ]);

            return null;
        }

        return is_array($row);
    }

    /**
     * Keep a trigger that is already installed. Dropping it before a create
     * that then fails would leave the table unprotected.
     *
     * @param list<string> $statements
     * @return list<string>
     */
    private static function missingTriggers(array $statements): array
    {
        $missing = [];
        foreach ($statements as $statement) {
            if (Preg::match('/^CREATE TRIGGER `([A-Za-z0-9_]+)`/', $statement, $match) !== 1) {
                $missing[] = $statement;
                continue;
            }
            $trigger = $match[1] ?? null;
            if (!is_string($trigger)) {
                $missing[] = $statement;
                continue;
            }
            $found = QueryUtils::querySingleRow(
                'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS'
                . ' WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = ?',
                [$trigger],
                false,
            );
            if (!is_array($found)) {
                $missing[] = $statement;
            }
        }

        return $missing;
    }

    /**
     * @param list<string> $statements
     */
    private static function run(array $statements): int
    {
        $failures = 0;
        foreach ($statements as $statement) {
            try {
                QueryUtils::sqlStatementThrowException($statement, [], true);
            } catch (SqlQueryException $failure) {
                $failures++;
                ServiceContainer::getLogger()->error(
                    'An audit trigger was not created. Binary logging requires log_bin_trust_function_creators=1.',
                    ['exception' => $failure],
                );
            }
        }

        return $failures;
    }
}
