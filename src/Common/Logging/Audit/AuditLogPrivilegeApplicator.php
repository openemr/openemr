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

    /**
     * Read-only check for whether any audit trigger for an existing table
     * is missing, mismatched, or unreadable.
     */
    public static function pending(): bool
    {
        $known = [];
        foreach (['log', 'log_comment_encrypt', 'log_chain_anchor'] as $table) {
            $present = self::tablePresent($table);
            if ($present === null) {
                return true;
            }
            if ($present) {
                $known[] = $table;
            }
        }
        $planned = AuditLogGrantPlan::triggersForKnownTables(AuditLogGrantPlan::triggerStatements(), $known);
        foreach ($planned as $statement) {
            if (self::creationPlan($statement) !== 'skip') {
                return true;
            }
        }

        return false;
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
        $planned = AuditLogGrantPlan::triggersForKnownTables(AuditLogGrantPlan::triggerStatements(), $known);
        self::run(self::missingTriggers($planned));
        $triggers = 0;
        foreach ($planned as $statement) {
            if (self::verifyTrigger($statement, logMismatch: true) !== 'skip') {
                $triggers++;
            }
        }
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
            if (self::creationPlan($statement) === 'create') {
                $missing[] = $statement;
            }
        }

        return $missing;
    }

    /**
     * create: the name is absent, so install it.
     * skip: the installed trigger matches the plan.
     * fail: the name is present with a different table, event, or body.
     *       The existing trigger is left in place.
     */
    public static function creationPlan(string $statement): string
    {
        return self::verifyTrigger($statement, logMismatch: false);
    }

    private static function verifyTrigger(string $statement, bool $logMismatch): string
    {
        $name = AuditLogGrantPlan::triggerName($statement);
        if ($name === null) {
            return self::planForRow($statement, null);
        }
        try {
            $found = QueryUtils::querySingleRow(
                'SELECT EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING, ACTION_STATEMENT'
                . ' FROM information_schema.TRIGGERS'
                . ' WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = ?',
                [$name],
                false,
            );
        } catch (SqlQueryException $failure) {
            ServiceContainer::getLogger()->error('The audit trigger catalog could not be read', [
                'trigger' => $name,
                'exception' => $failure,
            ]);

            return 'fail';
        }

        $row = is_array($found) ? $found : null;
        $plan = self::planForRow($statement, $row);
        if ($plan === 'fail' && $logMismatch) {
            ServiceContainer::getLogger()->error(
                'An existing audit trigger does not match the expected definition and was left in place',
                ['trigger' => $name],
            );
        }

        return $plan;
    }

    /**
     * create: the name is absent.
     * skip: the installed row is the same table, event, BEFORE timing, and body.
     * fail: a different trigger already has the name. It is left in place.
     *
     * @param array<string, mixed>|null $found
     */
    public static function planForRow(string $statement, ?array $found): string
    {
        if (Preg::match(
            "/^CREATE TRIGGER `([A-Za-z0-9_]+)` BEFORE (UPDATE|DELETE) ON `([A-Za-z0-9_]+)` FOR EACH ROW (.+)$/",
            $statement,
            $match,
        ) !== 1) {
            return 'create';
        }
        $event = $match[2] ?? '';
        $table = $match[3] ?? '';
        $body = $match[4] ?? '';
        if (!is_string($event) || !is_string($table) || !is_string($body)) {
            return 'create';
        }
        if ($found === null) {
            return 'create';
        }
        $installedTable = strtolower((string) ($found['EVENT_OBJECT_TABLE'] ?? ''));
        $installedEvent = strtoupper((string) ($found['EVENT_MANIPULATION'] ?? ''));
        $installedTiming = strtoupper((string) ($found['ACTION_TIMING'] ?? 'BEFORE'));
        $installedBody = self::oneLine((string) ($found['ACTION_STATEMENT'] ?? ''));
        $expectedBody = self::oneLine($body);
        if (
            $installedTable === strtolower($table)
            && $installedEvent === $event
            && $installedTiming === 'BEFORE'
            && $installedBody === $expectedBody
        ) {
            return 'skip';
        }

        return 'fail';
    }

    private static function oneLine(string $sql): string
    {
        $line = Preg::replace('/\s+/', ' ', trim($sql));

        return is_string($line) ? $line : trim($sql);
    }

    /**
     * @param list<string> $statements
     */
    private static function run(array $statements): void
    {
        foreach ($statements as $statement) {
            try {
                QueryUtils::sqlStatementThrowException($statement, [], true);
            } catch (SqlQueryException $failure) {
                ServiceContainer::getLogger()->error(
                    'An audit trigger was not created. Binary logging requires log_bin_trust_function_creators=1.',
                    ['exception' => $failure],
                );
            }
        }
    }
}
