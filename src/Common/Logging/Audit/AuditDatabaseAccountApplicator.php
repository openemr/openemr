<?php

/**
 * Creates the write-only database account that appends audit rows.
 *
 * The password is written under the site directory and is not included
 * in the returned message. A failure leaves the application account in place.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Core\OEGlobalsBag;
use Psr\Log\LoggerInterface;

final class AuditDatabaseAccountApplicator
{
    public static function ensure(LoggerInterface $logger): AuditAccountResult
    {
        $locked = false;
        try {
            $row = QueryUtils::querySingleRow(
                "SELECT GET_LOCK(CONCAT('openemr_audit_account', MD5(DATABASE())), 10) AS locked",
                [],
                false,
            );
            $got = is_array($row) ? ($row['locked'] ?? null) : null;
            $locked = $got === 1 || $got === '1';
            if (!$locked) {
                return self::unchanged();
            }

            return self::apply($logger);
        } catch (SqlQueryException $failure) {
            return self::failed($logger, $failure);
        } finally {
            if ($locked) {
                try {
                    QueryUtils::sqlStatementThrowException(
                        "SELECT RELEASE_LOCK(CONCAT('openemr_audit_account', MD5(DATABASE())))",
                        [],
                        true,
                    );
                } catch (SqlQueryException $failure) {
                    self::record($logger, $failure);
                }
            }
        }
    }

    private static function apply(LoggerInterface $logger): AuditAccountResult
    {
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        if ($siteDir === '') {
            return self::unchanged();
        }
        $existingCredential = AuditDatabaseCredential::read($siteDir);

        $options = DatabaseConnectionOptions::forSite($siteDir);
        $current = QueryUtils::querySingleRow('SELECT CURRENT_USER() AS account', [], false);
        $account = is_array($current) ? ($current['account'] ?? null) : null;
        if (!is_string($account) || $account === '') {
            return self::unchanged();
        }

        $trimmed = trim($account, " \t`'\"");
        $at = strrpos($trimmed, '@');
        if ($at === false || $at === 0 || $at === strlen($trimmed) - 1) {
            return self::unchanged();
        }
        $parsed = AuditLogGrantPlan::parseAccount($account);
        $auditUser = 'oe_audit_' . substr(hash('sha256', $options->dbname), 0, 12);
        if ($parsed['user'] === $auditUser || $options->user === $auditUser) {
            return self::unchanged();
        }
        if (!AuditLogGrantPlan::accepts($options->dbname, $parsed['user'], $parsed['host'])) {
            return self::unchanged();
        }
        $plan = new AuditLogGrantPlan(
            database: $options->dbname,
            applicationUser: $parsed['user'],
            applicationHost: $parsed['host'],
            auditUser: $auditUser,
            auditHost: $parsed['host'],
        );

        if ($existingCredential instanceof AuditDatabaseCredential) {
            return self::reapplyExistingGrants($logger, $options->dbname, $parsed['user'], $parsed['host'], $existingCredential);
        }

        if (!AuditDatabaseCredential::canStore($siteDir)) {
            return self::unchanged();
        }

        $exists = self::auditAccountExists($logger, $auditUser, $parsed['host']);
        if ($exists === null) {
            return self::unchanged();
        }
        if ($exists) {
            return new AuditAccountResult(
                false,
                'The audit database account already exists without a readable credential file. Rotate its password manually and update documents/logs_and_misc/audit-db.php.',
            );
        }

        $requireClause = self::transportRequirement($logger, $parsed['user'], $parsed['host']);
        if ($requireClause === null) {
            return self::unchanged();
        }

        $password = bin2hex(random_bytes(24));
        try {
            QueryUtils::sqlStatementThrowException($plan->createAccountStatement($password, $requireClause), [], true);
        } catch (SqlQueryException $failure) {
            self::record($logger, $failure);

            return self::notCreated();
        }

        try {
            $hasChainAnchor = self::tableExists($options->dbname, 'log_chain_anchor');
            $hasChainLink = self::tableExists($options->dbname, 'log_chain_link');
            $hasChainEpoch = self::tableExists($options->dbname, 'log_chain_epoch');
            $hasChainPending = self::tableExists($options->dbname, 'log_chain_pending');
        } catch (SqlQueryException $failure) {
            self::record($logger, $failure);
            if (!self::dropCreatedAccount($plan, $logger)) {
                return new AuditAccountResult(
                    false,
                    'A separate audit database account may exist, but its grants were not applied.',
                );
            }

            return self::notCreated();
        }
        foreach ($plan->grantStatements($hasChainAnchor, $hasChainLink, $hasChainEpoch, $hasChainPending) as $statement) {
            try {
                QueryUtils::sqlStatementThrowException($statement, [], true);
            } catch (SqlQueryException $failure) {
                self::record($logger, $failure);
                if (!self::dropCreatedAccount($plan, $logger)) {
                    return new AuditAccountResult(
                        false,
                        'A separate audit database account may exist, but its grants were not applied.',
                    );
                }

                return self::notCreated();
            }
        }

        try {
            AuditDatabaseCredential::create($auditUser, $password)->write($siteDir);
        } catch (\RuntimeException $failure) {
            self::record($logger, $failure);
            if (!self::dropCreatedAccount($plan, $logger)) {
                return new AuditAccountResult(
                    false,
                    'A separate audit database account may exist, but its credential was not stored.',
                );
            }

            return self::notCreated();
        }

        return new AuditAccountResult(true, 'The audit database credential was stored.');
    }

    /**
     * Throws SqlQueryException on query failure so a broken catalog check is
     * never mistaken for a missing table.
     */
    private static function tableExists(string $database, string $table): bool
    {
        $row = QueryUtils::querySingleRow(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ?',
            [$database, $table],
            false,
        );

        return is_array($row);
    }

    private static function reapplyExistingGrants(
        LoggerInterface $logger,
        string $database,
        string $applicationUser,
        string $applicationHost,
        AuditDatabaseCredential $credential,
    ): AuditAccountResult {
        $hosts = self::auditAccountHosts($logger, $credential->user);
        if ($hosts === null) {
            return new AuditAccountResult(
                false,
                'Audit database credentials are stored, but grants could not be verified on this connection. Run bin/console openemr:audit-account-narrow --apply as a privileged database user to update audit account grants.',
            );
        }
        if ($hosts === []) {
            return new AuditAccountResult(
                false,
                'Audit database credentials are stored, but the audit database account was not found in mysql.user. Recreate the audit account as a privileged database user and update documents/logs_and_misc/audit-db.php.',
            );
        }
        try {
            $hasChainAnchor = self::tableExists($database, 'log_chain_anchor');
            $hasChainLink = self::tableExists($database, 'log_chain_link');
            $hasChainEpoch = self::tableExists($database, 'log_chain_epoch');
            $hasChainPending = self::tableExists($database, 'log_chain_pending');
        } catch (SqlQueryException $failure) {
            self::record($logger, $failure);

            return new AuditAccountResult(
                false,
                'Audit database credentials are stored, but audit tables could not be inspected. Run bin/console openemr:audit-account-narrow --apply as a privileged database user to update audit account grants.',
            );
        }
        $reapplied = false;
        foreach ($hosts as $auditHost) {
            if (!AuditLogGrantPlan::accepts($database, $credential->user, $auditHost)) {
                continue;
            }
            $existingPlan = new AuditLogGrantPlan(
                database: $database,
                applicationUser: $applicationUser,
                applicationHost: $applicationHost,
                auditUser: $credential->user,
                auditHost: $auditHost,
            );
            foreach ($existingPlan->grantStatements($hasChainAnchor, $hasChainLink, $hasChainEpoch, $hasChainPending) as $statement) {
                try {
                    QueryUtils::sqlStatementThrowException($statement, [], true);
                    $reapplied = true;
                } catch (SqlQueryException $failure) {
                    $logger->warning(
                        'Could not verify or reapply audit database account grants on this connection',
                        ['code' => $failure->getCode(), 'sql_error' => $failure->sqlError],
                    );

                    return new AuditAccountResult(
                        false,
                        'Audit database credentials are stored, but grants could not be applied on this connection. Run bin/console openemr:audit-account-narrow --apply as a privileged database user.',
                    );
                }
            }
        }

        if (!$reapplied) {
            return new AuditAccountResult(
                false,
                'Audit database credentials are stored, but no matching audit account grants were verified. Run bin/console openemr:audit-account-narrow --apply as a privileged database user.',
            );
        }

        return new AuditAccountResult(
            true,
            'Audit database credentials are stored and grants were verified.',
        );
    }

    /**
     * Null when mysql.user cannot be read on the current connection.
     *
     * @return ?list<string>
     */
    private static function auditAccountHosts(LoggerInterface $logger, string $user): ?array
    {
        try {
            $rows = QueryUtils::fetchRecords('SELECT Host FROM mysql.user WHERE User = ?', [$user], true);
        } catch (SqlQueryException $failure) {
            $logger->warning(
                'Could not read mysql.user to verify audit database account grants',
                ['code' => $failure->getCode(), 'sql_error' => $failure->sqlError],
            );

            return null;
        }
        $hosts = [];
        foreach ($rows as $row) {
            $host = $row['Host'] ?? null;
            if (is_string($host) && $host !== '') {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }

    private static function auditAccountExists(LoggerInterface $logger, string $user, string $host): ?bool
    {
        try {
            $row = QueryUtils::querySingleRow(
                'SELECT User FROM mysql.user WHERE User = ? AND Host = ? LIMIT 1',
                [$user, $host],
                false
            );
        } catch (SqlQueryException $failure) {
            self::record($logger, $failure);

            return null;
        }

        return is_array($row);
    }

    /**
     * Null when the catalog cannot be read or uses a custom certificate clause
     * that cannot be copied safely.
     */
    private static function transportRequirement(LoggerInterface $logger, string $user, string $host): ?string
    {
        try {
            $row = QueryUtils::querySingleRow(
                'SELECT ssl_type FROM mysql.user WHERE User = ? AND Host = ? LIMIT 1',
                [$user, $host],
                false
            );
        } catch (SqlQueryException $failure) {
            self::record($logger, $failure);

            return null;
        }
        $sslType = is_array($row) ? ($row['ssl_type'] ?? null) : null;
        if (!is_string($sslType)) {
            return null;
        }

        return match (strtoupper($sslType)) {
            '' => '',
            'ANY' => 'REQUIRE SSL',
            'X509' => 'REQUIRE X509',
            default => null,
        };
    }

    private static function dropCreatedAccount(AuditLogGrantPlan $plan, LoggerInterface $logger): bool
    {
        try {
            QueryUtils::sqlStatementThrowException($plan->dropAccountStatement(), [], true);

            return true;
        } catch (SqlQueryException $failure) {
            self::record($logger, $failure);

            return false;
        }
    }

    private static function unchanged(
        string $message = 'The audit database account was not changed.',
    ): AuditAccountResult {

        return new AuditAccountResult(false, $message);
    }

    private static function notCreated(): AuditAccountResult
    {
        return new AuditAccountResult(
            false,
            'A separate audit database account was not created. The application account still appends audit rows.',
        );
    }

    /**
     * The statement is omitted. CREATE USER carries the new password.
     */
    private static function record(LoggerInterface $logger, \Throwable $failure): void
    {
        if ($failure instanceof SqlQueryException) {
            $logger->warning('The audit database account was not created', [
                'code' => $failure->getCode(),
                'sql_error' => $failure->sqlError,
            ]);

            return;
        }

        $logger->warning('The audit database account was not created', [
            'exception' => $failure,
        ]);
    }

    private static function failed(LoggerInterface $logger, SqlQueryException $failure): AuditAccountResult
    {
        self::record($logger, $failure);

        return self::unchanged();
    }
}
