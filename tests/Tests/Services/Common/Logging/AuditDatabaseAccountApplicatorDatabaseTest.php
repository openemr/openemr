<?php

/**
 * Database-backed tests for AuditDatabaseAccountApplicator::ensure().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Logging;

use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Logging\Audit\AuditDatabaseAccountApplicator;
use OpenEMR\Common\Logging\Audit\AuditDatabaseCredential;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AuditDatabaseAccountApplicatorDatabaseTest extends TestCase
{
    public function testEnsureGrantsExistingChainTablesWhenPrivileged(): void
    {
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        if ($siteDir === '') {
            self::markTestSkipped('OE_SITE_DIR is not set.');
        }

        try {
            QueryUtils::querySingleRow('SELECT 1 FROM mysql.user LIMIT 1', [], false);
        } catch (SqlQueryException) {
            self::markTestSkipped('Current database connection cannot read mysql.user.');
        }

        $options = DatabaseConnectionOptions::forSite($siteDir);
        $tmpSite = sys_get_temp_dir() . '/openemr-audit-app-priv-' . bin2hex(random_bytes(4));
        mkdir($tmpSite . '/documents/logs_and_misc', 0700, true);
        if (is_file($siteDir . '/sqlconf.php')) {
            copy($siteDir . '/sqlconf.php', $tmpSite . '/sqlconf.php');
        }

        $testUser = 'oe_audit_t' . bin2hex(random_bytes(3));
        $testPass = bin2hex(random_bytes(16));
        $createdUser = false;
        $bag = OEGlobalsBag::getInstance();

        try {
            try {
                QueryUtils::sqlStatementThrowException(
                    "CREATE USER '" . $testUser . "'@'%' IDENTIFIED BY '" . $testPass . "'",
                    [],
                    true,
                );
                $createdUser = true;
            } catch (SqlQueryException) {
                self::markTestSkipped('Current database connection cannot CREATE USER.');
            }

            $bag->set('OE_SITE_DIR', $tmpSite);
            AuditDatabaseCredential::create($testUser, $testPass)->write($tmpSite);

            $result = AuditDatabaseAccountApplicator::ensure(new NullLogger());
            self::assertTrue($result->succeeded, $result->message);
            self::assertStringContainsString('grants were verified', $result->message);

            $grantedTables = array_map(
                /** @param array<string, mixed> $r */
                static fn (array $r): string => is_string($r['Table_name'] ?? null) ? $r['Table_name'] : '',
                QueryUtils::fetchRecords(
                    'SELECT Table_name FROM mysql.tables_priv WHERE Db = ? AND User = ? AND Host = ?',
                    [$options->dbname, $testUser, '%'],
                    true,
                ),
            );
            self::assertContains('log', $grantedTables);
            self::assertContains('log_comment_encrypt', $grantedTables);
            self::assertContains('api_log', $grantedTables);

            foreach (['log_chain_anchor', 'log_chain_link', 'log_chain_pending', 'log_chain_epoch'] as $chainTable) {
                $exists = QueryUtils::querySingleRow(
                    'SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ?',
                    [$options->dbname, $chainTable],
                    false,
                );
                if (is_array($exists)) {
                    self::assertContains($chainTable, $grantedTables);
                }
            }
        } finally {
            $bag->set('OE_SITE_DIR', $siteDir);
            if ($createdUser) {
                try {
                    QueryUtils::sqlStatementThrowException("DROP USER IF EXISTS '" . $testUser . "'@'%'", [], true);
                } catch (SqlQueryException) {
                    // Best-effort cleanup.
                }
            }
            @unlink($tmpSite . '/documents/logs_and_misc/audit-db.php');
            @unlink($tmpSite . '/sqlconf.php');
            @rmdir($tmpSite . '/documents/logs_and_misc');
            @rmdir($tmpSite . '/documents');
            @rmdir($tmpSite);
        }
    }

    public function testEnsureReportsActionNeededWhenUnprivileged(): void
    {
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        if ($siteDir === '') {
            self::markTestSkipped('OE_SITE_DIR is not set.');
        }

        try {
            QueryUtils::querySingleRow('SELECT 1 FROM mysql.user LIMIT 1', [], false);
            self::markTestSkipped('Current database connection can read mysql.user.');
        } catch (SqlQueryException) {
            // Expected on standard application account connections.
        }

        $tmpSite = sys_get_temp_dir() . '/openemr-audit-app-unpriv-' . bin2hex(random_bytes(4));
        mkdir($tmpSite . '/documents/logs_and_misc', 0700, true);
        if (is_file($siteDir . '/sqlconf.php')) {
            copy($siteDir . '/sqlconf.php', $tmpSite . '/sqlconf.php');
        }

        $bag = OEGlobalsBag::getInstance();
        try {
            $bag->set('OE_SITE_DIR', $tmpSite);
            AuditDatabaseCredential::create('oe_audit_unpriv0000', bin2hex(random_bytes(16)))->write($tmpSite);

            $result = AuditDatabaseAccountApplicator::ensure(new NullLogger());
            self::assertFalse($result->succeeded);
            self::assertStringContainsString('openemr:audit-account-narrow', $result->message);
        } finally {
            $bag->set('OE_SITE_DIR', $siteDir);
            @unlink($tmpSite . '/documents/logs_and_misc/audit-db.php');
            @unlink($tmpSite . '/sqlconf.php');
            @rmdir($tmpSite . '/documents/logs_and_misc');
            @rmdir($tmpSite . '/documents');
            @rmdir($tmpSite);
        }
    }
}
