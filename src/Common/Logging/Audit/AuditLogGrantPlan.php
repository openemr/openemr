<?php

/**
 * Statements that create and grant the write-only audit database account.
 *
 * Names that are not simple identifiers are refused.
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
    public const array AUDIT_TABLES = [
        'log',
        'log_comment_encrypt',
        'api_log',
        'log_chain_anchor',
        'log_chain_link',
        'log_chain_pending',
        'log_chain_epoch',
    ];

    public const array GLOBAL_WRITE_PRIVILEGES = [
        'INSERT',
        'UPDATE',
        'DELETE',
        'DROP',
        'ALTER',
        'TRIGGER',
        'INDEX',
        'SUPER',
        'CREATE USER',
        'ROLE_ADMIN',
        'SYSTEM_USER',
    ];

    public function __construct(
        public string $database,
        public string $applicationUser,
        public string $applicationHost,
        public string $auditUser,
        public string $auditHost,
    ) {
        self::assertPart($database, '/^[A-Za-z0-9_$-]+\z/', 'The audit database name is not a simple identifier.');
        foreach ([$applicationUser, $applicationHost, $auditUser, $auditHost] as $name) {
            self::assertPart($name, '/^[A-Za-z0-9_.:%-]+\z/', 'The audit account name is not a simple identifier.');
        }
    }

    public static function accepts(string $database, string $user, string $host): bool
    {
        if (Preg::match('/^[A-Za-z0-9_$-]+\z/', $database) !== 1) {
            return false;
        }
        foreach ([$user, $host] as $name) {
            if (Preg::match('/^[A-Za-z0-9_.:%-]+\z/', $name) !== 1) {
                return false;
            }
        }

        return true;
    }

    private static function assertPart(string $name, string $pattern, string $message): void
    {
        if ($pattern === "") {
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
     * Exclusive creation: fails if an account at this identity already exists,
     * so a pre-existing account password is never rotated.
     */
    public function createAccountStatement(string $password, string $requireClause = ''): string
    {
        if (Preg::match('/^[0-9a-f]+\z/', $password) !== 1) {
            throw new \InvalidArgumentException('The audit password must be hexadecimal.');
        }
        if (!in_array($requireClause, ['', 'REQUIRE SSL', 'REQUIRE X509'], true)) {
            throw new \InvalidArgumentException('Unsupported audit transport requirement.');
        }
        $audit = $this->account($this->auditUser, $this->auditHost);
        $suffix = $requireClause !== '' ? ' ' . $requireClause : '';

        return 'CREATE USER ' . $audit . " IDENTIFIED BY '" . $password . "'" . $suffix;
    }

    /**
     * Replace a database-wide GRANT ALL with an explicit list that omits
     * update, delete, drop, alter, trigger, and index on the audit tables.
     * Drop is what truncate requires; omitting alter, trigger, and index
     * prevents schema tampering, triggers, and unique-index DoS on audit
     * tables. A direct revoke of those privileges fails with error 1147 while
     * GRANT ALL is still in place.
     *
     * @return list<string>
     */
    public static function narrowApplicationStatements(string $database, string $user, string $host): array
    {
        if (!self::accepts($database, $user, $host)) {
            throw new \InvalidArgumentException('The database account name is not a simple identifier.');
        }
        $account = "'" . $user . "'@'" . $host . "'";
        $schema = '`' . $database . '`';
        // MariaDB will not revoke one table out of a database-wide privilege.
        // Update, delete, drop, alter, trigger, and index are granted per table
        // instead, skipping every audit table.
        $keep = 'SELECT, INSERT, CREATE, REFERENCES, '
            . 'CREATE TEMPORARY TABLES, LOCK TABLES, EXECUTE, CREATE VIEW, SHOW VIEW, '
            . 'CREATE ROUTINE, ALTER ROUTINE, EVENT';
        return [
            'REVOKE ALL PRIVILEGES ON ' . $schema . '.* FROM ' . $account,
            'GRANT ' . $keep . ' ON ' . $schema . '.* TO ' . $account,
        ];
    }

    /**
     * @param list<string> $tables
     * @return list<string>
     */
    public static function tablePrivilegeStatements(string $database, string $user, string $host, array $tables): array
    {
        if (!self::accepts($database, $user, $host)) {
            throw new \InvalidArgumentException('The database account name is not a simple identifier.');
        }
        $account = "'" . $user . "'@'" . $host . "'";
        $schema = '`' . $database . '`';
        $statements = [];
        foreach ($tables as $table) {
            // Any name information_schema lists is quoted, so a table such as
            // module-data keeps its update and delete grants.
            if ($table === '' || str_contains($table, "\0") || in_array($table, self::AUDIT_TABLES, true)) {
                continue;
            }
            $statements[] = 'GRANT UPDATE, DELETE, DROP, ALTER, TRIGGER, INDEX ON ' . $schema . '.`' . str_replace('`', '``', $table) . '` TO ' . $account;
        }

        return $statements;
    }

    /**
     * Revoke any pre-existing table-level grants on audit tables (for example,
     * a temporary ALTER grant added for an upgrade) so narrowing leaves no
     * residual write privileges on audit tables.
     *
     * @param list<string> $grantedTables Table names currently listed in mysql.tables_priv for the account
     * @return list<string>
     */
    public static function revokeAuditTableStatements(string $database, string $user, string $host, array $grantedTables): array
    {
        if (!self::accepts($database, $user, $host)) {
            throw new \InvalidArgumentException('The database account name is not a simple identifier.');
        }
        $account = "'" . $user . "'@'" . $host . "'";
        $schema = '`' . $database . '`';
        $statements = [];
        foreach ($grantedTables as $table) {
            if (in_array($table, self::AUDIT_TABLES, true)) {
                $statements[] = 'REVOKE ALL PRIVILEGES ON ' . $schema . '.`' . $table . '` FROM ' . $account;
            }
        }

        return $statements;
    }

    public static function restoreApplicationPrivilegesStatement(string $database, string $user, string $host): string
    {
        if (!self::accepts($database, $user, $host)) {
            throw new \InvalidArgumentException('The database account name is not a simple identifier.');
        }

        return 'GRANT ALL PRIVILEGES ON `' . $database . '`.* TO ' . "'" . $user . "'@'" . $host . "'";
    }

    public function dropAccountStatement(): string
    {
        return 'DROP USER ' . $this->account($this->auditUser, $this->auditHost);
    }

    /**
     * @return list<string>
     */
    public function grantStatements(
        bool $includeChainAnchor = false,
        bool $includeChainLink = false,
        bool $includeChainEpoch = false,
        bool $includeChainPending = false,
    ): array {
        $audit = $this->account($this->auditUser, $this->auditHost);
        $database = '`' . $this->database . '`';

        $statements = [
            'GRANT INSERT ON ' . $database . '.`log` TO ' . $audit,
            'GRANT SELECT, INSERT ON ' . $database . '.`log_comment_encrypt` TO ' . $audit,
            'GRANT INSERT ON ' . $database . '.`api_log` TO ' . $audit,
        ];
        if ($includeChainAnchor) {
            $statements[] = 'GRANT SELECT, INSERT, UPDATE ON ' . $database . '.`log_chain_anchor` TO ' . $audit;
        }
        if ($includeChainLink) {
            $statements[] = 'GRANT SELECT, INSERT ON ' . $database . '.`log_chain_link` TO ' . $audit;
        }
        if ($includeChainPending) {
            $statements[] = 'GRANT SELECT, INSERT, DELETE ON ' . $database . '.`log_chain_pending` TO ' . $audit;
        }
        if ($includeChainEpoch) {
            $statements[] = 'GRANT SELECT ON ' . $database . '.`log_chain_epoch` TO ' . $audit;
        }
        $statements[] = 'GRANT SELECT ON ' . $database . '.`gacl_aro` TO ' . $audit;
        $statements[] = 'GRANT SELECT ON ' . $database . '.`gacl_groups_aro_map` TO ' . $audit;
        $statements[] = 'GRANT SELECT ON ' . $database . '.`gacl_aro_groups` TO ' . $audit;

        return $statements;
    }

    private function account(string $user, string $host): string
    {
        return "'" . $user . "'@'" . $host . "'";
    }
}
