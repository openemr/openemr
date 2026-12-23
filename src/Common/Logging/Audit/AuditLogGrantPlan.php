<?php

/**
 * Statements that keep audit rows from being updated or deleted.
 *
 * A database-wide grant cannot be narrowed by revoking one table, so the
 * enforcement that works for the application account is a trigger. Names
 * that are not simple identifiers are refused.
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

final readonly class AuditLogGrantPlan
{
    public function __construct(
        public string $database,
        public string $applicationUser,
        public string $applicationHost,
        public string $auditUser,
        public string $auditHost,
    ) {
        self::assertPart($database, '/^[A-Za-z0-9_$-]+$/', 'The audit database name is not a simple identifier.');
        foreach ([$applicationUser, $applicationHost, $auditUser, $auditHost] as $name) {
            self::assertPart($name, '/^[A-Za-z0-9_.:%-]+$/', 'The audit account name is not a simple identifier.');
        }
    }

    private static function assertPart(string $name, string $pattern, string $message): void
    {
        if ($pattern === '') {
            throw new \InvalidArgumentException($message);
        }
        if (Preg::match($pattern, $name) !== 1) {
            throw new \InvalidArgumentException($message);
        }
    }

    /**
     * @return array{user: string, host: string}
     */
    public static function parseAccount(string $currentUser): array
    {
        $account = trim($currentUser, " \t`'\"");
        $at = strrpos($account, '@');
        if ($at === false || $at === 0) {
            throw new \InvalidArgumentException('The database account is not user@host.');
        }

        return [
            'user' => trim(substr($account, 0, $at), " `'"),
            'host' => trim(substr($account, $at + 1), " `'"),
        ];
    }

    /**
     * @return list<string>
     */
    public static function triggerStatements(): array
    {
        $blocks = [
            ['audit_log_block_update', 'log', 'UPDATE'],
            ['audit_log_block_delete', 'log', 'DELETE'],
            ['audit_log_comment_block_update', 'log_comment_encrypt', 'UPDATE'],
            ['audit_log_comment_block_delete', 'log_comment_encrypt', 'DELETE'],
            ['audit_log_anchor_block_delete', 'log_chain_anchor', 'DELETE'],
        ];
        $statements = [];
        foreach ($blocks as [$name, $table, $event]) {
            $statements[] = 'CREATE TRIGGER `' . $name . '` BEFORE ' . $event
                . ' ON `' . $table . '` FOR EACH ROW'
                . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The audit log cannot be changed.'";
        }

        return $statements;
    }

    /**
     * @return list<string>
     */
    public static function triggerNames(): array
    {
        $names = [];
        foreach (self::triggerStatements() as $statement) {
            $name = self::triggerName($statement);
            if ($name !== null) {
                $names[] = $name;
            }
        }

        return $names;
    }

    public static function triggerName(string $statement): ?string
    {
        if (Preg::match('/^CREATE TRIGGER `([A-Za-z0-9_]+)`/', $statement, $match) !== 1) {
            return null;
        }
        $name = $match[1] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * Skip a trigger whose table is not installed yet. The chain table
     * arrives with the chain schema, and a missing table is not a failure.
     *
     * @param list<string> $statements
     * @param list<string> $tables
     * @return list<string>
     */
    public static function triggersForKnownTables(array $statements, array $tables): array
    {
        $known = [];
        foreach ($tables as $table) {
            $known[strtolower($table)] = true;
        }
        $kept = [];
        foreach ($statements as $statement) {
            $table = null;
            if (Preg::match('/\bON\s+`([A-Za-z0-9_]+)`/i', $statement, $match) === 1) {
                $captured = $match[1] ?? null;
                $table = is_string($captured) ? $captured : null;
            }
            if (is_string($table) && !isset($known[strtolower($table)])) {
                continue;
            }
            $kept[] = $statement;
        }

        return $kept;
    }

    /**
     * @return list<string>
     */
    public function accountStatements(string $password): array
    {
        if (Preg::match('/^[0-9a-f]+$/', $password) !== 1) {
            throw new \InvalidArgumentException('The audit password must be hexadecimal.');
        }
        $audit = $this->account($this->auditUser, $this->auditHost);
        $database = '`' . $this->database . '`';

        return [
            'CREATE USER IF NOT EXISTS ' . $audit . " IDENTIFIED BY '" . $password . "'",
            'ALTER USER ' . $audit . " IDENTIFIED BY '" . $password . "'",
            'GRANT SELECT, INSERT ON ' . $database . '.`log` TO ' . $audit,
            'GRANT SELECT, INSERT ON ' . $database . '.`log_comment_encrypt` TO ' . $audit,
            'GRANT SELECT, INSERT, UPDATE ON ' . $database . '.`log_chain_anchor` TO ' . $audit,
            'GRANT INSERT ON ' . $database . '.`api_log` TO ' . $audit,
            'GRANT SELECT ON ' . $database . '.`gacl_aro` TO ' . $audit,
            'GRANT SELECT ON ' . $database . '.`gacl_groups_aro_map` TO ' . $audit,
            'GRANT SELECT ON ' . $database . '.`gacl_aro_groups` TO ' . $audit,
        ];
    }

    private function account(string $user, string $host): string
    {
        return "'" . $user . "'@'" . $host . "'";
    }
}
