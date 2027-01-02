<?php

/**
 * Database-backed tests for AuditAccountNarrowCommand effective privilege verification.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Logging;

use Composer\Pcre\Preg;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Command\AuditAccountNarrowCommand;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class AuditAccountNarrowCommandDatabaseTest extends TestCase
{
    public function testApplyFailsWhenRoleStillGrantsAuditTableDeletes(): void
    {
        [$rootConn, $rootUser, $rootPass, $dbHost, $dbPort, $dbName] = $this->connectRoot();
        $appHost = $this->clientHostFor($rootConn, $dbHost);
        $suffix = bin2hex(random_bytes(3));
        $appUser = 'oe_nrw_r_' . $suffix;
        $appPass = bin2hex(random_bytes(12));
        $roleName = 'oe_role_' . $suffix;
        $tmpSite = sys_get_temp_dir() . '/openemr-narrow-role-' . $suffix;
        mkdir($tmpSite, 0700, true);

        $bag = OEGlobalsBag::getInstance();
        $prevSite = $bag->getString('OE_SITE_DIR');
        $prevEnv = getenv('OPENEMR_TEST_ROOT_PASS');
        putenv('OPENEMR_TEST_ROOT_PASS=' . $rootPass);

        try {
            $rootConn->executeStatement("CREATE USER '{$appUser}'@'{$appHost}' IDENTIFIED BY '{$appPass}'");
            $rootConn->executeStatement("GRANT ALL PRIVILEGES ON " . chr(96) . $dbName . chr(96) . ".* TO '{$appUser}'@'{$appHost}'");
            $rootConn->executeStatement("CREATE ROLE '{$roleName}'");
            $rootConn->executeStatement("GRANT DELETE, UPDATE ON " . chr(96) . $dbName . chr(96) . ".* TO '{$roleName}'");
            $rootConn->executeStatement("GRANT '{$roleName}' TO '{$appUser}'@'{$appHost}'");
            self::setDefaultRole($rootConn, $roleName, $appUser, $appHost);
            $rootConn->executeStatement('FLUSH PRIVILEGES');

            $bag->set('OE_SITE_DIR', $tmpSite);
            $command = new AuditAccountNarrowCommand(
                optionsReader: static fn (string $dir): DatabaseConnectionOptions => new DatabaseConnectionOptions(
                    dbname: $dbName,
                    host: $dbHost,
                    port: $dbPort,
                    user: $appUser,
                    password: $appPass,
                ),
            );
            $tester = new CommandTester($command);
            $status = $tester->execute([
                '--site' => basename($tmpSite),
                '--app-host' => $appHost,
                '--root-user' => $rootUser,
                '--root-password-env' => 'OPENEMR_TEST_ROOT_PASS',
                '--apply' => true,
            ]);

            self::assertSame(Command::FAILURE, $status);
            $display = Preg::replace('/\s+/', ' ', $tester->getDisplay());
            self::assertStringContainsString('CURRENT_USER()', $display);
            self::assertStringContainsString($appUser . '@' . $appHost, $display);
            self::assertStringContainsString('DELETE allowed on log', $display);
        } finally {
            $bag->set('OE_SITE_DIR', $prevSite);
            if ($prevEnv === false) {
                putenv('OPENEMR_TEST_ROOT_PASS');
            } else {
                putenv('OPENEMR_TEST_ROOT_PASS=' . $prevEnv);
            }
            try {
                $rootConn->executeStatement("DROP ROLE IF EXISTS '{$roleName}'");
                $rootConn->executeStatement("DROP USER IF EXISTS '{$appUser}'@'{$appHost}'");
            } catch (DbalException) {
            }
            $rootConn->close();
            @rmdir($tmpSite);
        }
    }

    public function testApplyFailsWhenSecondHostAccountStillHasFullGrants(): void
    {
        [$rootConn, $rootUser, $rootPass, $dbHost, $dbPort, $dbName] = $this->connectRoot();
        $appHost = $this->clientHostFor($rootConn, $dbHost);
        $suffix = bin2hex(random_bytes(3));
        $appUser = 'oe_nrw_h_' . $suffix;
        $appPass = bin2hex(random_bytes(12));
        $tmpSite = sys_get_temp_dir() . '/openemr-narrow-host-' . $suffix;
        mkdir($tmpSite, 0700, true);

        $bag = OEGlobalsBag::getInstance();
        $prevSite = $bag->getString('OE_SITE_DIR');
        $prevEnv = getenv('OPENEMR_TEST_ROOT_PASS');
        putenv('OPENEMR_TEST_ROOT_PASS=' . $rootPass);

        try {
            $rootConn->executeStatement("CREATE USER '{$appUser}'@'%' IDENTIFIED BY '{$appPass}'");
            $rootConn->executeStatement("GRANT ALL PRIVILEGES ON " . chr(96) . $dbName . chr(96) . ".* TO '{$appUser}'@'%'");
            $rootConn->executeStatement("CREATE USER '{$appUser}'@'{$appHost}' IDENTIFIED BY '{$appPass}'");
            $rootConn->executeStatement("GRANT ALL PRIVILEGES ON " . chr(96) . $dbName . chr(96) . ".* TO '{$appUser}'@'{$appHost}'");
            $rootConn->executeStatement('FLUSH PRIVILEGES');

            $bag->set('OE_SITE_DIR', $tmpSite);
            $command = new AuditAccountNarrowCommand(
                optionsReader: static fn (string $dir): DatabaseConnectionOptions => new DatabaseConnectionOptions(
                    dbname: $dbName,
                    host: $dbHost,
                    port: $dbPort,
                    user: $appUser,
                    password: $appPass,
                ),
            );
            $tester = new CommandTester($command);
            // Narrow '%' while the server authenticates the site's 127.0.0.1 connection as appUser@127.0.0.1.
            $status = $tester->execute([
                '--site' => basename($tmpSite),
                '--app-host' => '%',
                '--root-user' => $rootUser,
                '--root-password-env' => 'OPENEMR_TEST_ROOT_PASS',
                '--apply' => true,
            ]);

            self::assertSame(Command::FAILURE, $status);
            $display = Preg::replace('/\s+/', ' ', $tester->getDisplay());
            self::assertStringContainsString('CURRENT_USER()', $display);
            self::assertStringContainsString($appUser . '@' . $appHost, $display);
            self::assertStringContainsString('DELETE allowed on log', $display);
        } finally {
            $bag->set('OE_SITE_DIR', $prevSite);
            if ($prevEnv === false) {
                putenv('OPENEMR_TEST_ROOT_PASS');
            } else {
                putenv('OPENEMR_TEST_ROOT_PASS=' . $prevEnv);
            }
            try {
                $rootConn->executeStatement("DROP USER IF EXISTS '{$appUser}'@'%'");
                $rootConn->executeStatement("DROP USER IF EXISTS '{$appUser}'@'{$appHost}'");
            } catch (DbalException) {
            }
            $rootConn->close();
            @rmdir($tmpSite);
        }
    }

    public function testApplyFailsWhenRoleStillGrantsAColumnUpdate(): void
    {
        [$rootConn, $rootUser, $rootPass, $dbHost, $dbPort, $dbName] = $this->connectRoot();
        $appHost = $this->clientHostFor($rootConn, $dbHost);
        $suffix = bin2hex(random_bytes(3));
        $appUser = 'oe_nrw_c_' . $suffix;
        $appPass = bin2hex(random_bytes(12));
        $roleName = 'oe_role_c_' . $suffix;
        $escapedDb = str_replace('_', '\\_', $dbName);

        try {
            $rootConn->executeStatement("CREATE USER '{$appUser}'@'{$appHost}' IDENTIFIED BY '{$appPass}'");
            $rootConn->executeStatement("GRANT ALL PRIVILEGES ON `{$dbName}`.* TO '{$appUser}'@'{$appHost}'");
            $rootConn->executeStatement("CREATE ROLE '{$roleName}'");
            $rootConn->executeStatement("GRANT UPDATE (comments) ON `{$dbName}`.log TO '{$roleName}'");
            $rootConn->executeStatement("GRANT ALTER ON `{$escapedDb}`.* TO '{$roleName}'");
            $rootConn->executeStatement("GRANT '{$roleName}' TO '{$appUser}'@'{$appHost}'");
            self::setDefaultRole($rootConn, $roleName, $appUser, $appHost);

            $tester = $this->runApply($rootUser, $rootPass, $appHost, new DatabaseConnectionOptions(
                dbname: $dbName,
                host: $dbHost,
                port: $dbPort,
                user: $appUser,
                password: $appPass,
            ));

            self::assertSame(Command::FAILURE, $tester->getStatusCode());
            $display = Preg::replace('/[\s!]+/', ' ', $tester->getDisplay());
            self::assertStringContainsString('SHOW GRANTS allows UPDATE on', $display);
            self::assertStringContainsString('SHOW GRANTS allows ALTER on', $display);
        } finally {
            $rootConn->executeStatement("DROP ROLE IF EXISTS '{$roleName}'");
            $rootConn->executeStatement("DROP USER IF EXISTS '{$appUser}'@'{$appHost}'");
            $rootConn->close();
        }
    }

    public function testApplySaysWhenTheSiteLoginCannotBeChecked(): void
    {
        [$rootConn, $rootUser, $rootPass, $dbHost, $dbPort, $dbName] = $this->connectRoot();
        $appUser = 'oe_nrw_u_' . bin2hex(random_bytes(3));
        $appPass = bin2hex(random_bytes(12));
        // A documentation address, so this machine cannot log in as the account.
        $appHost = '192.0.2.10';

        try {
            $rootConn->executeStatement("CREATE USER '{$appUser}'@'{$appHost}' IDENTIFIED BY '{$appPass}'");
            $rootConn->executeStatement("GRANT ALL PRIVILEGES ON `{$dbName}`.* TO '{$appUser}'@'{$appHost}'");

            $tester = $this->runApply($rootUser, $rootPass, $appHost, new DatabaseConnectionOptions(
                dbname: $dbName,
                host: $dbHost,
                port: $dbPort,
                user: $appUser,
                password: $appPass,
            ));

            self::assertSame(Command::FAILURE, $tester->getStatusCode());
            $display = Preg::replace('/[\s!]+/', ' ', $tester->getDisplay());
            self::assertStringContainsString('were changed, but they could not be checked', $display);
        } finally {
            $rootConn->executeStatement("DROP USER IF EXISTS '{$appUser}'@'{$appHost}'");
            $rootConn->close();
        }
    }

    private function runApply(string $rootUser, string $rootPass, string $appHost, DatabaseConnectionOptions $options): CommandTester
    {
        $tmpSite = sys_get_temp_dir() . '/openemr-narrow-' . bin2hex(random_bytes(4));
        mkdir($tmpSite, 0700, true);
        $bag = OEGlobalsBag::getInstance();
        $prevSite = $bag->getString('OE_SITE_DIR');
        putenv('OPENEMR_TEST_ROOT_PASS=' . $rootPass);
        try {
            $bag->set('OE_SITE_DIR', $tmpSite);
            $tester = new CommandTester(new AuditAccountNarrowCommand(
                optionsReader: static fn (string $dir): DatabaseConnectionOptions => $options,
            ));
            $tester->execute([
                '--site' => basename($tmpSite),
                '--app-host' => $appHost,
                '--root-user' => $rootUser,
                '--root-password-env' => 'OPENEMR_TEST_ROOT_PASS',
                '--apply' => true,
            ]);

            return $tester;
        } finally {
            $bag->set('OE_SITE_DIR', $prevSite);
            putenv('OPENEMR_TEST_ROOT_PASS');
            rmdir($tmpSite);
        }
    }

    private function clientHostFor(Connection $rootConn, string $dbHost): string
    {
        if ($dbHost === 'localhost') {
            return 'localhost';
        }
        $raw = $rootConn->fetchOne('SELECT USER()');
        if (is_string($raw) && str_contains($raw, '@')) {
            return substr($raw, (int) strrpos($raw, '@') + 1);
        }

        return '127.0.0.1';
    }

    /**
     * @return array{0: Connection, 1: string, 2: string, 3: string, 4: int, 5: string}
     */
    private function connectRoot(): array
    {
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        if ($siteDir === '') {
            self::markTestSkipped('OE_SITE_DIR is not set.');
        }
        $options = DatabaseConnectionOptions::forSite($siteDir);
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
                try {
                    $params = $options->toDbalParams();
                    $params['host'] = $tryHost;
                    $params['user'] = 'root';
                    $params['password'] = $pass;
                    $conn = DriverManager::getConnection($params);
                    $conn->fetchOne('SELECT 1 FROM mysql.user LIMIT 1');

                    return [$conn, 'root', $pass, $tryHost, $dbPort, $options->dbname];
                } catch (DbalException) {
                }
            }
        }

        self::markTestSkipped('Unable to open a privileged root database connection.');
    }

    /**
     * MariaDB writes SET DEFAULT ROLE ... FOR, MySQL writes SET DEFAULT ROLE ... TO.
     */
    private static function setDefaultRole(Connection $rootConn, string $roleName, string $user, string $host): void
    {
        $version = $rootConn->fetchOne('SELECT VERSION()');
        $keyword = is_string($version) && stripos($version, 'mariadb') !== false ? 'FOR' : 'TO';
        $rootConn->executeStatement("SET DEFAULT ROLE '{$roleName}' {$keyword} '{$user}'@'{$host}'");
    }
}
