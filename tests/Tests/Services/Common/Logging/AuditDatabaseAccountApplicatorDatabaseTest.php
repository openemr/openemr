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

        $options = DatabaseConnectionOptions::forSite($siteDir);
        [$rootDb, $rootHost] = $this->openPrivilegedAdodbConnection($options);

        $tmpSite = sys_get_temp_dir() . '/openemr-audit-app-priv-' . bin2hex(random_bytes(4));
        mkdir($tmpSite . '/documents/logs_and_misc', 0700, true);
        if (is_file($siteDir . '/sqlconf.php')) {
            copy($siteDir . '/sqlconf.php', $tmpSite . '/sqlconf.php');
        }

        $testUser = 'oe_audit_t' . bin2hex(random_bytes(3));
        $testPass = bin2hex(random_bytes(16));
        $createdUser = false;
        $bag = OEGlobalsBag::getInstance();
        $origAdodb = self::getAdodb();

        try {
            self::setAdodb($rootDb);
            QueryUtils::sqlStatementThrowException(
                "CREATE USER '" . $testUser . "'@'%' IDENTIFIED BY '" . $testPass . "'",
                [],
                true,
            );
            $createdUser = true;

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
            if ($createdUser) {
                try {
                    QueryUtils::sqlStatementThrowException("DROP USER IF EXISTS '" . $testUser . "'@'%'", [], true);
                } catch (SqlQueryException) {
                }
            }
            self::setAdodb($origAdodb);
            $rootDb->Close();
            $bag->set('OE_SITE_DIR', $siteDir);
            @unlink($tmpSite . '/documents/logs_and_misc/audit-db.php');
            @unlink($tmpSite . '/sqlconf.php');
            @rmdir($tmpSite . '/documents/logs_and_misc');
            @rmdir($tmpSite . '/documents');
            @rmdir($tmpSite);
        }
    }

    public function testEnsureCreatesTheAuditAccountWhenNoneIsStored(): void
    {
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        if ($siteDir === '') {
            self::markTestSkipped('OE_SITE_DIR is not set.');
        }

        $options = DatabaseConnectionOptions::forSite($siteDir);
        [$rootDb, $rootHost] = $this->openPrivilegedAdodbConnection($options);

        $tmpSite = sys_get_temp_dir() . '/openemr-audit-app-create-' . bin2hex(random_bytes(4));
        mkdir($tmpSite . '/documents/logs_and_misc', 0700, true);
        if (is_file($siteDir . '/sqlconf.php')) {
            copy($siteDir . '/sqlconf.php', $tmpSite . '/sqlconf.php');
        }

        $auditUser = 'oe_audit_' . substr(hash('sha256', $options->dbname), 0, 12);
        $bag = OEGlobalsBag::getInstance();
        $origAdodb = self::getAdodb();
        $auditHost = null;

        try {
            self::setAdodb($rootDb);
            $current = QueryUtils::querySingleRow('SELECT CURRENT_USER() AS account', [], false);
            $account = is_array($current) && is_string($current['account'] ?? null) ? $current['account'] : '';
            $at = strrpos($account, '@');
            self::assertNotFalse($at, 'CURRENT_USER() did not name an account.');
            $host = substr($account, $at + 1);
            $existing = QueryUtils::querySingleRow(
                'SELECT 1 AS present FROM mysql.user WHERE User = ? AND Host = ?',
                [$auditUser, $host],
                false,
            );
            if (is_array($existing)) {
                self::markTestSkipped('The audit account for this database already exists.');
            }
            $auditHost = $host;

            $bag->set('OE_SITE_DIR', $tmpSite);
            $result = AuditDatabaseAccountApplicator::ensure(new NullLogger());
            self::assertTrue($result->succeeded, $result->message);

            $credential = AuditDatabaseCredential::read($tmpSite);
            self::assertInstanceOf(AuditDatabaseCredential::class, $credential);
            self::assertSame($auditUser, $credential->user);

            $grantedTables = array_map(
                /** @param array<string, mixed> $r */
                static fn (array $r): string => is_string($r['Table_name'] ?? null) ? $r['Table_name'] : '',
                QueryUtils::fetchRecords(
                    'SELECT Table_name FROM mysql.tables_priv WHERE Db = ? AND User = ? AND Host = ?',
                    [$options->dbname, $auditUser, $host],
                    true,
                ),
            );
            self::assertContains('log', $grantedTables);
            self::assertContains('log_comment_encrypt', $grantedTables);

            $auditDb = $this->connectAdodb($rootHost, $options->port ?? 3306, $credential->user, $credential->password, $options->dbname);
            self::assertNotNull($auditDb, 'The stored audit credential could not log in.');
            $auditDb->Close();
        } finally {
            self::setAdodb($rootDb);
            if ($auditHost !== null) {
                try {
                    QueryUtils::sqlStatementThrowException("DROP USER IF EXISTS '" . $auditUser . "'@'" . $auditHost . "'", [], true);
                } catch (SqlQueryException) {
                }
            }
            self::setAdodb($origAdodb);
            $rootDb->Close();
            $bag->set('OE_SITE_DIR', $siteDir);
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

        $options = DatabaseConnectionOptions::forSite($siteDir);
        [$rootDb, $rootHost] = $this->openPrivilegedAdodbConnection($options);

        $tmpSite = sys_get_temp_dir() . '/openemr-audit-app-unpriv-' . bin2hex(random_bytes(4));
        mkdir($tmpSite . '/documents/logs_and_misc', 0700, true);
        if (is_file($siteDir . '/sqlconf.php')) {
            copy($siteDir . '/sqlconf.php', $tmpSite . '/sqlconf.php');
        }

        $unprivUser = 'oe_unpriv_' . bin2hex(random_bytes(3));
        $unprivPass = bin2hex(random_bytes(12));
        $unprivHost = $rootHost === 'localhost' ? 'localhost' : '%';
        $unprivDb = null;
        $bag = OEGlobalsBag::getInstance();
        $origAdodb = self::getAdodb();

        try {
            self::setAdodb($rootDb);
            QueryUtils::sqlStatementThrowException(
                "CREATE USER '" . $unprivUser . "'@'" . $unprivHost . "' IDENTIFIED BY '" . $unprivPass . "'",
                [],
                true,
            );
            QueryUtils::sqlStatementThrowException(
                "GRANT ALL PRIVILEGES ON " . chr(96) . $options->dbname . chr(96) . ".* TO '" . $unprivUser . "'@'" . $unprivHost . "'",
                [],
                true,
            );
            QueryUtils::sqlStatementThrowException('FLUSH PRIVILEGES', [], true);

            $unprivDb = $this->connectAdodb($rootHost, $options->port ?? 3306, $unprivUser, $unprivPass, $options->dbname);
            self::assertNotNull($unprivDb, 'Unable to connect as temporary unprivileged test user.');

            self::setAdodb($unprivDb);
            $bag->set('OE_SITE_DIR', $tmpSite);
            AuditDatabaseCredential::create('oe_audit_unpriv0000', bin2hex(random_bytes(16)))->write($tmpSite);

            $result = AuditDatabaseAccountApplicator::ensure(new NullLogger());
            self::assertFalse($result->succeeded);
            self::assertStringContainsString('openemr:audit-account-narrow', $result->message);
        } finally {
            if ($unprivDb instanceof \ADOConnection) {
                $unprivDb->Close();
            }
            self::setAdodb($rootDb);
            try {
                QueryUtils::sqlStatementThrowException(
                    "DROP USER IF EXISTS '" . $unprivUser . "'@'" . $unprivHost . "'",
                    [],
                    true,
                );
            } catch (SqlQueryException) {
            }
            self::setAdodb($origAdodb);
            $rootDb->Close();
            $bag->set('OE_SITE_DIR', $siteDir);
            @unlink($tmpSite . '/documents/logs_and_misc/audit-db.php');
            @unlink($tmpSite . '/sqlconf.php');
            @rmdir($tmpSite . '/documents/logs_and_misc');
            @rmdir($tmpSite . '/documents');
            @rmdir($tmpSite);
        }
    }

    /**
     * Open a separate privileged root ADOdb connection without relying on sqlconf.php's login.
     *
     * @return array{0: \ADOConnection, 1: string}
     */
    private function openPrivilegedAdodbConnection(DatabaseConnectionOptions $options): array
    {
        $dbHost = ($options->host ?? '') !== '' ? $options->host : '127.0.0.1';
        $dbPort = $options->port ?? 3306;

        $passwords = [];
        foreach (['MYSQL_ROOT_PASSWORD', 'OPENEMR_MYSQL_ROOT_PASSWORD', 'MYSQL_ROOT_PASS'] as $envName) {
            $val = getenv($envName);
            if (is_string($val)) {
                $passwords[] = $val;
            }
        }
        $passwords[] = '';
        $passwords[] = 'root';
        $passwords = array_values(array_unique($passwords));

        foreach ($passwords as $pass) {
            foreach ([$dbHost, 'localhost'] as $tryHost) {
                $conn = $this->connectAdodb($tryHost, $dbPort, 'root', $pass, $options->dbname);
                if ($conn === null) {
                    continue;
                }
                $rs = @$conn->Execute('SELECT 1 FROM mysql.user LIMIT 1');
                if ($rs !== false) {
                    return [$conn, $tryHost];
                }
                $conn->Close();
            }
        }

        self::markTestSkipped('Unable to open a privileged root database connection.');
    }

    private function connectAdodb(
        string $host,
        int $port,
        string $user,
        string $password,
        string $dbname,
    ): ?\ADOConnection {
        $conn = ADONewConnection('mysqli_log');
        if (!$conn instanceof \ADOConnection) {
            return null;
        }
        $conn->port = $port;
        $ok = @$conn->Connect($host, $user, $password, $dbname);
        if (!$ok) {
            return null;
        }
        $conn->SetFetchMode(ADODB_FETCH_ASSOC);

        return $conn;
    }

    private static function getAdodb(): mixed
    {
        $adodb = $GLOBALS['adodb'] ?? null;

        return is_array($adodb) ? ($adodb['db'] ?? null) : null;
    }

    private static function setAdodb(mixed $conn): void
    {
        $adodb = $GLOBALS['adodb'] ?? null;
        if (!is_array($adodb)) {
            $adodb = [];
        }
        $adodb['db'] = $conn;
        $GLOBALS['adodb'] = $adodb;
    }
}
