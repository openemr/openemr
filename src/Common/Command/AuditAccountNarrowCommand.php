<?php

/**
 * Narrows the application database account so it cannot alter or delete audit log tables.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Command;

use Composer\Pcre\Preg;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\ParameterType;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Logging\Audit\AuditDatabaseCredential;
use OpenEMR\Common\Logging\Audit\AuditLogGrantPlan;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final class AuditAccountNarrowCommand extends Command
{
    /**
     * @param ?\Closure(string, string, string): array{tables: list<string>, grantedTables?: list<string>, auditHosts?: list<string>, checkGlobalPrivileges?: \Closure(): list<string>, verifyEffectiveNarrowing?: \Closure(list<string>): array{currentUser: string, violations: list<string>, inactiveRoles?: list<string>}, execute: \Closure(string): void, close: \Closure(): void} $connector
     * @param ?\Closure(string): DatabaseConnectionOptions $optionsReader
     */
    public function __construct(
        private readonly ?\Closure $connector = null,
        private readonly ?\Closure $optionsReader = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('openemr:audit-account-narrow')
            ->setDescription('Narrow the application database account so it cannot modify or delete audit tables')
            ->addOption('site', null, InputOption::VALUE_REQUIRED, 'OpenEMR site id', 'default')
            ->addOption('app-host', null, InputOption::VALUE_REQUIRED, 'Host part of the application MySQL/MariaDB account (defaults to the site db host)')
            ->addOption('root-user', null, InputOption::VALUE_REQUIRED, 'Privileged DBA/root database user', 'root')
            ->addOption('root-password-env', null, InputOption::VALUE_REQUIRED, 'Environment variable holding the DBA/root password')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Execute the privilege statements instead of printing a dry-run SQL plan');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $siteOption = $input->getOption('site');
        $site = is_string($siteOption) && $siteOption !== '' ? $siteOption : 'default';
        if (!Preg::isMatch('/\A[A-Za-z0-9_.-]+\z/', $site) || $site === '.' || $site === '..') {
            $io->error('Invalid site identifier: ' . $site);

            return Command::FAILURE;
        }
        $siteDir = $this->resolveSiteDir($site);
        if ($siteDir === '' || !is_dir($siteDir)) {
            $io->error('Site directory not found: ' . $site);

            return Command::FAILURE;
        }

        try {
            $options = $this->optionsReader instanceof \Closure
                ? ($this->optionsReader)($siteDir)
                : DatabaseConnectionOptions::forSite($siteDir);
        } catch (\RuntimeException | DbalException $failure) {
            $io->error('Unable to read site database configuration: ' . $failure->getMessage());

            return Command::FAILURE;
        }

        $appHostOption = $input->getOption('app-host');
        $appHost = is_string($appHostOption) && $appHostOption !== '' ? $appHostOption : ($options->host ?? '');
        if (!AuditLogGrantPlan::accepts($options->dbname, $options->user, $appHost)) {
            $io->error('Database name, application user, or host contains characters not supported by the grant plan.');

            return Command::FAILURE;
        }

        $rootUserOption = $input->getOption('root-user');
        $rootUser = is_string($rootUserOption) && $rootUserOption !== '' ? $rootUserOption : 'root';
        $passwordEnvOption = $input->getOption('root-password-env');
        $rootPassword = '';
        if (is_string($passwordEnvOption) && $passwordEnvOption !== '') {
            $envValue = getenv($passwordEnvOption);
            if ($envValue === false) {
                $io->error('Environment variable is not set: ' . $passwordEnvOption);

                return Command::FAILURE;
            }
            $rootPassword = $envValue;
        }

        $existingCredentialPath = AuditDatabaseCredential::existingPath($siteDir);
        $auditCredential = AuditDatabaseCredential::read($siteDir);
        if ($existingCredentialPath !== null && !$auditCredential instanceof AuditDatabaseCredential) {
            $owner = AuditDatabaseCredential::ownerName($existingCredentialPath);
            $io->error(sprintf(
                'Audit database credential file %s exists but could not be read by this process (owned by %s), or it does not hold a valid user and password. Re-run this command as %s so the audit account grants are updated. If that does not help, repair the file.',
                $existingCredentialPath,
                $owner,
                $owner,
            ));

            return Command::FAILURE;
        }
        try {
            $session = $this->openSession($options, $appHost, $rootUser, $rootPassword, $auditCredential?->user);
        } catch (\RuntimeException | DbalException $failure) {
            $io->error('Unable to connect with privileged database credentials: ' . $failure->getMessage());

            return Command::FAILURE;
        }

        $apply = (bool) $input->getOption('apply');
        try {
            $tables = $session['tables'];
            if ($tables === []) {
                $io->error('No base tables were found in database ' . $options->dbname . '.');

                return Command::FAILURE;
            }

            $revokeTableStatements = AuditLogGrantPlan::revokeAuditTableStatements(
                $options->dbname,
                $options->user,
                $appHost,
                $session['grantedTables'] ?? [],
            );
            $narrowStatements = AuditLogGrantPlan::narrowApplicationStatements($options->dbname, $options->user, $appHost);
            $tableStatements = AuditLogGrantPlan::tablePrivilegeStatements($options->dbname, $options->user, $appHost, $tables);
            $auditGrantStatements = [];
            if ($auditCredential instanceof AuditDatabaseCredential) {
                $hasAnchor = in_array('log_chain_anchor', $tables, true);
                $hasLink = in_array('log_chain_link', $tables, true);
                $hasEpoch = in_array('log_chain_epoch', $tables, true);
                $hasPending = in_array('log_chain_pending', $tables, true);
                foreach ($session['auditHosts'] ?? [] as $auditHost) {
                    if (!AuditLogGrantPlan::accepts($options->dbname, $auditCredential->user, $auditHost)) {
                        continue;
                    }
                    $auditPlan = new AuditLogGrantPlan(
                        database: $options->dbname,
                        applicationUser: $options->user,
                        applicationHost: $appHost,
                        auditUser: $auditCredential->user,
                        auditHost: $auditHost,
                    );
                    array_push(
                        $auditGrantStatements,
                        ...$auditPlan->grantStatements($hasAnchor, $hasLink, $hasEpoch, $hasPending),
                    );
                }
            }
            if ($auditCredential instanceof AuditDatabaseCredential && $auditGrantStatements === []) {
                $io->error(sprintf(
                    "Audit database credential for '%s' is stored on disk, but no matching account was found in mysql.user. Recreate the audit account before narrowing the application account.",
                    $auditCredential->user,
                ));

                return Command::FAILURE;
            }

            $statements = [...$revokeTableStatements, ...$narrowStatements, ...$tableStatements, ...$auditGrantStatements];

            if (!$apply) {
                foreach ($statements as $statement) {
                    $output->writeln($statement . ';');
                }
                $dryGlobal = isset($session['checkGlobalPrivileges'])
                    ? ($session['checkGlobalPrivileges'])()
                    : [];
                if ($dryGlobal !== []) {
                    $io->warning(sprintf(
                        "Application account '%s'@'%s' holds server-wide (*.*) privileges that can modify audit tables: %s. Narrowing with --apply will fail until those global grants are narrowed manually.",
                        $options->user,
                        $appHost,
                        implode(', ', $dryGlobal),
                    ));
                }
                if ($existingCredentialPath === null) {
                    $io->note('No audit database credential file was found for this site; no separate audit account will be updated.');
                }
                $io->note(sprintf('Dry run: %d statements planned (%d non-audit tables). Re-run with --apply to execute.', count($statements), count($tableStatements)));

                return Command::SUCCESS;
            }

            $existingGlobal = isset($session['checkGlobalPrivileges'])
                ? ($session['checkGlobalPrivileges'])()
                : [];
            if ($existingGlobal !== []) {
                $io->error(sprintf(
                    "Application account '%s'@'%s' holds server-wide (*.*) privileges that can modify audit tables: %s. No grants were changed; narrow or replace those global grants manually first.",
                    $options->user,
                    $appHost,
                    implode(', ', $existingGlobal),
                ));

                return Command::FAILURE;
            }

            $revoked = false;
            foreach ($statements as $index => $statement) {
                try {
                    ($session['execute'])($statement);
                } catch (\RuntimeException | DbalException $failure) {
                    $io->error('Narrowing failed while executing statement #' . ($index + 1) . ': ' . $failure->getMessage());
                    if ($revoked) {
                        $restore = AuditLogGrantPlan::restoreApplicationPrivilegesStatement($options->dbname, $options->user, $appHost);
                        try {
                            ($session['execute'])($restore);
                            $io->warning('Restored GRANT ALL PRIVILEGES on `' . $options->dbname . '`.* for ' . $options->user . '@' . $appHost . '. Audit tables are NOT narrowed.');
                        } catch (\RuntimeException | DbalException $restoreFailure) {
                            $io->error('Failed to restore application database privileges: ' . $restoreFailure->getMessage() . '. Re-apply GRANT ALL or re-run this command immediately.');
                        }
                    }

                    return Command::FAILURE;
                }
                if ($index >= count($revokeTableStatements)) {
                    $revoked = true;
                }
            }

            if (isset($session['verifyEffectiveNarrowing'])) {
                try {
                    $verification = ($session['verifyEffectiveNarrowing'])($tables);
                } catch (\RuntimeException | DbalException $failure) {
                    $io->error(sprintf(
                        "The grants for '%s'@'%s' were changed, but they could not be checked with the site's own database login: %s. Run this command again from a host where that login works.",
                        $options->user,
                        $appHost,
                        $failure->getMessage(),
                    ));

                    return Command::FAILURE;
                }
                if ($verification['violations'] !== []) {
                    $io->error(sprintf(
                        "Effective privilege check failed for site connection CURRENT_USER() = %s (narrowed '%s'@'%s'). The application can still modify audit tables: %s. Check role grants and matching host entries in mysql.user.",
                        $verification['currentUser'],
                        $options->user,
                        $appHost,
                        implode('; ', $verification['violations']),
                    ));

                    return Command::FAILURE;
                }
                $inactiveRoles = $verification['inactiveRoles'] ?? [];
                if ($inactiveRoles !== []) {
                    $io->warning(sprintf(
                        "'%s'@'%s' has roles that are not active: %s. SHOW GRANTS does not list their privileges, and the account can run SET ROLE to use them. Revoke these roles or check that they cannot modify audit tables.",
                        $options->user,
                        $appHost,
                        implode(', ', $inactiveRoles),
                    ));
                }
            }

            if ($existingCredentialPath === null) {
                $io->note('No audit database credential file was found for this site; no separate audit account was updated.');
            }

            $io->success(sprintf(
                "Narrowed application account '%s'@'%s' on database %s (%d non-audit tables granted; audit tables excluded).",
                $options->user,
                $appHost,
                $options->dbname,
                count($tableStatements),
            ));

            return Command::SUCCESS;
        } finally {
            ($session['close'])();
        }
    }

    private function resolveSiteDir(string $site): string
    {
        $configured = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        if ($configured !== '' && basename($configured) === $site) {
            return $configured;
        }
        $fileroot = OEGlobalsBag::getInstance()->getString('fileroot');
        if ($fileroot !== '') {
            return rtrim($fileroot, '/') . '/sites/' . $site;
        }

        return '';
    }

    /**
     * @return array{tables: list<string>, grantedTables?: list<string>, auditHosts?: list<string>, checkGlobalPrivileges?: \Closure(): list<string>, verifyEffectiveNarrowing?: \Closure(list<string>): array{currentUser: string, violations: list<string>, inactiveRoles?: list<string>}, execute: \Closure(string): void, close: \Closure(): void}
     */
    private function openSession(
        DatabaseConnectionOptions $options,
        string $appHost,
        string $rootUser,
        #[\SensitiveParameter] string $rootPassword,
        ?string $auditUser = null,
    ): array {
        if ($this->connector instanceof \Closure) {
            return ($this->connector)($options->dbname, $rootUser, $rootPassword);
        }

        $params = $options->toDbalParams();
        $params['user'] = $rootUser;
        $params['password'] = $rootPassword;
        $conn = DriverManager::getConnection($params);
        try {
            $rows = $conn->fetchAllNumeric(
                "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE'",
                [$options->dbname],
            );
            $tables = [];
            foreach ($rows as $row) {
                if (isset($row[0]) && is_string($row[0]) && $row[0] !== '') {
                    $tables[] = $row[0];
                }
            }
            $grantedRows = $conn->fetchFirstColumn(
                'SELECT Table_name FROM mysql.tables_priv WHERE Db = ? AND User = ? AND Host = ?',
                [$options->dbname, $options->user, $appHost],
            );
            $grantedTables = [];
            foreach ($grantedRows as $tableName) {
                if (is_string($tableName) && $tableName !== '') {
                    $grantedTables[] = $tableName;
                }
            }
            $auditHosts = [];
            if ($auditUser !== null && $auditUser !== '') {
                $hostRows = $conn->fetchFirstColumn(
                    'SELECT Host FROM mysql.user WHERE User = ?',
                    [$auditUser],
                );
                foreach ($hostRows as $host) {
                    if (is_string($host) && $host !== '') {
                        $auditHosts[] = $host;
                    }
                }
            }
        } catch (DbalException $failure) {
            $conn->close();
            throw $failure;
        }

        $grantee = "'" . $options->user . "'@'" . $appHost . "'";

        return [
            'tables' => $tables,
            'grantedTables' => $grantedTables,
            'auditHosts' => $auditHosts,
            'checkGlobalPrivileges' => static function () use ($conn, $grantee): array {
                $rows = $conn->fetchAllAssociative(
                    "SELECT PRIVILEGE_TYPE, IS_GRANTABLE FROM information_schema.user_privileges WHERE GRANTEE = ? AND (PRIVILEGE_TYPE IN (?) OR IS_GRANTABLE = 'YES') ORDER BY PRIVILEGE_TYPE ASC",
                    [$grantee, AuditLogGrantPlan::GLOBAL_WRITE_PRIVILEGES],
                    [ParameterType::STRING, ArrayParameterType::STRING],
                );
                $found = [];
                $hasGrantOption = false;
                foreach ($rows as $row) {
                    $priv = $row['PRIVILEGE_TYPE'] ?? null;
                    if (is_string($priv) && in_array($priv, AuditLogGrantPlan::GLOBAL_WRITE_PRIVILEGES, true)) {
                        $found[$priv] = true;
                    }
                    if (($row['IS_GRANTABLE'] ?? null) === 'YES') {
                        $hasGrantOption = true;
                    }
                }
                if ($hasGrantOption) {
                    $found['GRANT OPTION'] = true;
                }

                return array_keys($found);
            },
            'verifyEffectiveNarrowing' => static function (array $existingTables) use ($conn, $options): array {
                $appConn = DriverManager::getConnection($options->toDbalParams());
                try {
                    $rawUser = $appConn->fetchOne('SELECT CURRENT_USER()');
                    $currentUser = is_string($rawUser) && $rawUser !== '' ? $rawUser : 'unknown';
                    $violations = [];
                    $presentAuditTables = [];

                    foreach (AuditLogGrantPlan::AUDIT_TABLES as $auditTable) {
                        if (!in_array($auditTable, $existingTables, true)) {
                            continue;
                        }
                        $presentAuditTables[] = $auditTable;
                        $quotedTable = chr(96) . $auditTable . chr(96);

                        $outcome = self::probeOutcome($appConn, 'DELETE FROM ' . $quotedTable . ' WHERE 0');
                        if ($outcome !== null) {
                            $violations[] = 'DELETE ' . $outcome . ' on ' . $auditTable;
                        }

                        $column = $conn->fetchOne(
                            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION ASC LIMIT 1',
                            [$options->dbname, $auditTable],
                        );
                        if (is_string($column) && Preg::isMatch('/\A[A-Za-z0-9_]+\z/', $column)) {
                            $quotedCol = chr(96) . $column . chr(96);
                            $outcome = self::probeOutcome($appConn, 'UPDATE ' . $quotedTable . ' SET ' . $quotedCol . ' = ' . $quotedCol . ' WHERE 0');
                            if ($outcome !== null) {
                                $violations[] = 'UPDATE ' . $outcome . ' on ' . $auditTable;
                            }
                        }
                    }

                    $rawGrants = $appConn->fetchFirstColumn('SHOW GRANTS');
                    $grantLines = [];
                    foreach ($rawGrants as $line) {
                        if (is_string($line)) {
                            $grantLines[] = $line;
                        }
                    }
                    array_push($violations, ...self::findForbiddenGrants($grantLines, $options->dbname, $presentAuditTables));
                    $rawActive = $appConn->fetchOne('SELECT CURRENT_ROLE()');

                    return [
                        'currentUser' => $currentUser,
                        'violations' => $violations,
                        'inactiveRoles' => self::findInactiveRoles(
                            self::findGrantedRoles($grantLines),
                            is_string($rawActive) ? $rawActive : '',
                        ),
                    ];
                } finally {
                    $appConn->close();
                }
            },
            'execute' => static function (string $sql) use ($conn): void {
                $conn->executeStatement($sql);
            },
            'close' => static function () use ($conn): void {
                $conn->close();
            },
        ];
    }

    /**
     * Null when the server denies the statement (table or column access),
     * otherwise what happened. Any other error proves nothing about the grants.
     */
    private static function probeOutcome(Connection $appConn, string $sql): ?string
    {
        try {
            $appConn->executeStatement($sql);
        } catch (DbalException $failure) {
            return in_array($failure->getCode(), [1142, 1143], true) ? null : 'could not be checked';
        }

        return 'allowed';
    }

    /**
     * Inspect SHOW GRANTS lines from the application connection for write or DDL
     * privileges on *.*, the site database, or any existing audit table. A grant
     * on some columns counts, and so does a database name written as a pattern.
     *
     * @param list<string> $grantLines
     * @param list<string> $auditTables
     * @return list<string>
     */
    public static function findForbiddenGrants(array $grantLines, string $database, array $auditTables): array
    {
        $forbidden = ['ALL PRIVILEGES', 'ALL', 'DELETE', 'UPDATE', 'DROP', 'ALTER', 'TRIGGER', 'INDEX'];
        $dbLower = strtolower($database);
        $auditLower = array_map(strtolower(...), $auditTables);
        $violations = [];

        foreach ($grantLines as $line) {
            if (Preg::match('/\AGRANT\s+(.+?)\s+ON\s+(.+?)\s+TO\s+/i', trim($line), $match) !== 1) {
                continue;
            }
            $privList = $match[1] ?? '';
            $targetRaw = $match[2] ?? '';
            $target = strtolower(str_replace([chr(96), ' '], '', $targetRaw));

            $global = $target === '*.*';
            $applies = $global || (str_ends_with($target, '.*') && self::databasePatternMatches(substr($target, 0, -2), $dbLower));
            if (!$applies) {
                foreach ($auditLower as $tbl) {
                    if ($target === $dbLower . '.' . $tbl) {
                        $applies = true;
                        break;
                    }
                }
            }
            if (!$applies) {
                continue;
            }

            // UPDATE (`comments`, `user`) is an UPDATE. Drop the column list before splitting on commas.
            $privileges = explode(',', Preg::replace('/\([^)]*\)/', '', $privList));
            $tokens = array_map(static fn (string $p): string => strtoupper(trim($p)), $privileges);
            foreach ($tokens as $token) {
                if (in_array($token, $forbidden, true) || ($global && in_array($token, AuditLogGrantPlan::GLOBAL_WRITE_PRIVILEGES, true))) {
                    $violations[] = sprintf('SHOW GRANTS allows %s on %s', $token, $targetRaw);
                }
            }
        }

        return array_values(array_unique($violations));
    }

    /**
     * Roles granted to the account. SHOW GRANTS lists a role grant as a line
     * with no ON clause.
     *
     * @param list<string> $grantLines
     * @return list<string>
     */
    public static function findGrantedRoles(array $grantLines): array
    {
        $roles = [];
        foreach ($grantLines as $line) {
            if (Preg::match('/\AGRANT\s+(.+?)\s+TO\s+/i', trim($line), $match) !== 1) {
                continue;
            }
            $granted = $match[1] ?? '';
            if (Preg::isMatch('/\sON\s/i', ' ' . $granted . ' ')) {
                continue;
            }
            foreach (explode(',', $granted) as $role) {
                $role = trim($role);
                if ($role !== '') {
                    $roles[] = $role;
                }
            }
        }

        return array_values(array_unique($roles));
    }

    /**
     * Granted roles that CURRENT_ROLE() does not name. MySQL reports
     * `role`@`%`, MariaDB reports the bare role name, and both report
     * nothing or NONE when no role is active.
     *
     * @param list<string> $grantedRoles
     * @return list<string>
     */
    public static function findInactiveRoles(array $grantedRoles, string $currentRole): array
    {
        $normalize = static function (string $role): string {
            $name = explode('@', $role, 2)[0];

            return strtolower(trim($name, " \t`'\""));
        };
        $active = [];
        foreach (explode(',', $currentRole) as $role) {
            $name = $normalize($role);
            if ($name !== '' && $name !== 'none') {
                $active[] = $name;
            }
        }

        return array_values(array_filter(
            $grantedRoles,
            static fn (string $role): bool => !in_array($normalize($role), $active, true),
        ));
    }

    /**
     * The database name of a grant is a LIKE pattern: my\_db names my_db,
     * and an unescaped _ or % is a wildcard.
     */
    private static function databasePatternMatches(string $pattern, string $database): bool
    {
        return fnmatch(strtr($pattern, ['\\_' => '_', '\\%' => '%', '_' => '?', '%' => '*']), $database);
    }
}
