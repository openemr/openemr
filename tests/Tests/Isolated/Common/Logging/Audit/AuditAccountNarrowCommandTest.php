<?php

/**
 * Tests for the audit account narrowing console command.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging\Audit;

use Composer\Pcre\Preg;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Command\AuditAccountNarrowCommand;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class AuditAccountNarrowCommandTest extends TestCase
{
    private string $baseDir;

    private string $siteDir;

    private bool $hadFileroot = false;

    private mixed $previousFileroot = null;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . '/openemr-narrow-cmd-' . bin2hex(random_bytes(4));
        $this->siteDir = $this->baseDir . '/sites/default';
        mkdir($this->siteDir, 0700, true);
        $bag = OEGlobalsBag::getInstance();
        $this->hadFileroot = $bag->has('fileroot');
        $this->previousFileroot = $this->hadFileroot ? $bag->get('fileroot') : null;
        $bag->set('fileroot', $this->baseDir);
    }

    protected function tearDown(): void
    {
        @rmdir($this->siteDir);
        @rmdir($this->baseDir . '/sites');
        @rmdir($this->baseDir);
        $bag = OEGlobalsBag::getInstance();
        if ($this->hadFileroot) {
            $bag->set('fileroot', $this->previousFileroot);
        } else {
            $bag->remove('fileroot');
        }
    }

    public function testDryRunPrintsPlanWithoutExecutingStatements(): void
    {
        $executed = [];
        $command = $this->makeCommand(
            ['log', 'log_comment_encrypt', 'api_log', 'log_chain_anchor', 'log_chain_link', 'log_chain_epoch', 'users', 'patient_data'],
            static function (string $sql) use (&$executed): void {
                $executed[] = $sql;
            },
        );

        $tester = new CommandTester($command);
        $status = $tester->execute(['--app-host' => 'localhost']);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame([], $executed);
        $display = $tester->getDisplay();
        self::assertStringContainsString("REVOKE ALL PRIVILEGES ON `openemr`.* FROM 'app'@'localhost';", $display);
        self::assertStringContainsString("GRANT UPDATE, DELETE, DROP, ALTER, TRIGGER, INDEX ON `openemr`.`users` TO 'app'@'localhost';", $display);
        self::assertStringContainsString("GRANT UPDATE, DELETE, DROP, ALTER, TRIGGER, INDEX ON `openemr`.`patient_data` TO 'app'@'localhost';", $display);
        self::assertStringNotContainsString("`openemr`.`log`", $display);
        self::assertStringNotContainsString("`openemr`.`log_chain_anchor`", $display);
        self::assertStringNotContainsString("`openemr`.`log_chain_link`", $display);
        self::assertStringNotContainsString("`openemr`.`log_chain_epoch`", $display);
    }

    public function testApplyExecutesAllStatementsAndReportsSuccess(): void
    {
        $executed = [];
        $command = $this->makeCommand(
            ['log', 'users'],
            static function (string $sql) use (&$executed): void {
                $executed[] = $sql;
            },
        );

        $tester = new CommandTester($command);
        $status = $tester->execute(['--app-host' => 'localhost', '--apply' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertCount(3, $executed);
        self::assertStringContainsString("REVOKE ALL PRIVILEGES ON `openemr`.* FROM 'app'@'localhost'", $executed[0]);
        self::assertStringContainsString("GRANT UPDATE, DELETE, DROP, ALTER, TRIGGER, INDEX ON `openemr`.`users` TO 'app'@'localhost'", $executed[2]);
        $display = Preg::replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('1 non-audit tables granted', $display);
    }

    public function testApplyFailureAfterRevokeRestoresBroadGrantAndReturnsFailure(): void
    {
        $executed = [];
        $command = $this->makeCommand(
            ['log', 'users'],
            static function (string $sql) use (&$executed): void {
                $executed[] = $sql;
                if (str_contains($sql, '`users`')) {
                    throw new \RuntimeException('simulated grant error');
                }
            },
        );

        $tester = new CommandTester($command);
        $status = $tester->execute(['--app-host' => 'localhost', '--apply' => true]);

        self::assertSame(Command::FAILURE, $status);
        self::assertCount(4, $executed);
        self::assertSame("GRANT ALL PRIVILEGES ON `openemr`.* TO 'app'@'localhost'", $executed[3]);
        $display = Preg::replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Audit tables are NOT narrowed', $display);
    }

    public function testApplyFailureWhenRestoreAlsoFailsReportsBothErrors(): void
    {
        $command = $this->makeCommand(
            ['log', 'users'],
            static function (string $sql): void {
                if (str_contains($sql, '`users`')) {
                    throw new \RuntimeException('simulated grant error');
                }
                if (str_starts_with($sql, 'GRANT ALL PRIVILEGES')) {
                    throw new \RuntimeException('restore denied');
                }
            },
        );

        $tester = new CommandTester($command);
        $status = $tester->execute(['--app-host' => 'localhost', '--apply' => true]);

        self::assertSame(Command::FAILURE, $status);
        $display = Preg::replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('simulated grant error', $display);
        self::assertStringContainsString('Failed to restore application database privileges: restore denied', $display);
    }

    public function testApplyRevokesPreExistingAuditTableGrants(): void
    {
        $executed = [];
        $command = $this->makeCommand(
            ['log', 'log_comment_encrypt', 'users'],
            static function (string $sql) use (&$executed): void {
                $executed[] = $sql;
            },
            ['log_comment_encrypt', 'users'],
        );

        $tester = new CommandTester($command);
        $status = $tester->execute(['--app-host' => 'localhost', '--apply' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame("REVOKE ALL PRIVILEGES ON `openemr`.`log_comment_encrypt` FROM 'app'@'localhost'", $executed[0]);
        self::assertSame("REVOKE ALL PRIVILEGES ON `openemr`.* FROM 'app'@'localhost'", $executed[1]);
    }

    public function testInvalidSiteNameIsRejected(): void
    {
        $command = $this->makeCommand(['users'], static function (string $sql): void {
        });
        $tester = new CommandTester($command);
        $status = $tester->execute(['--site' => '../etc', '--app-host' => 'localhost']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('Invalid site identifier', $tester->getDisplay());
    }

    /**
     * @param list<string> $tables
     * @param \Closure(string): void $execute
     * @param list<string> $grantedTables
     */
    private function makeCommand(array $tables, \Closure $execute, array $grantedTables = []): AuditAccountNarrowCommand
    {
        $options = new DatabaseConnectionOptions(
            host: 'localhost',
            port: 3306,
            dbname: 'openemr',
            user: 'app',
            password: 'secret',
        );

        return new AuditAccountNarrowCommand(
            connector: static fn (string $db, string $user, string $pass): array => [
                'tables' => $tables,
                'grantedTables' => $grantedTables,
                'execute' => $execute,
                'close' => static function (): void {
                },
            ],
            optionsReader: static fn (string $dir): DatabaseConnectionOptions => $options,
        );
    }

    public function testApplyFailsWhenAccountStillHasGlobalWritePrivileges(): void
    {
        $tmpSite = sys_get_temp_dir() . '/openemr-narrow-global-' . bin2hex(random_bytes(4));
        mkdir($tmpSite, 0700, true);
        $bag = OEGlobalsBag::getInstance();
        $hadSite = $bag->has('OE_SITE_DIR');
        $prevSite = $hadSite ? $bag->get('OE_SITE_DIR') : null;
        $executed = [];
        try {
            $bag->set('OE_SITE_DIR', $tmpSite);
            $command = new AuditAccountNarrowCommand(
                connector: static function (string $db, string $user, string $pass) use (&$executed): array {
                    return [
                        'tables' => ['log', 'users'],
                        'grantedTables' => [],
                        'checkGlobalPrivileges' => static fn (): array => ['DELETE', 'UPDATE'],
                        'execute' => static function (string $sql) use (&$executed): void {
                            $executed[] = $sql;
                        },
                        'close' => static function (): void {
                        },
                    ];
                },
                optionsReader: static fn (string $siteDir): DatabaseConnectionOptions => new DatabaseConnectionOptions(
                    dbname: 'openemr',
                    host: '127.0.0.1',
                    port: 3306,
                    user: 'app',
                    password: 'secret',
                ),
            );

            $tester = new CommandTester($command);
            $status = $tester->execute(['--site' => basename($tmpSite), '--app-host' => 'localhost', '--apply' => true]);

            self::assertSame(Command::FAILURE, $status);
            $display = $tester->getDisplay();
            self::assertStringContainsString('DELETE, UPDATE', $display);
            self::assertStringContainsString('server-wide (*.*)', $display);
            foreach ($executed as $sql) {
                self::assertStringNotContainsString('ON *.*', $sql);
            }
        } finally {
            if ($hadSite) {
                $bag->set('OE_SITE_DIR', $prevSite);
            } else {
                $bag->remove('OE_SITE_DIR');
            }
            @rmdir($tmpSite);
        }
    }

    public function testApplyReappliesAuditAccountGrantsWhenCredentialExists(): void
    {
        $tmpSite = sys_get_temp_dir() . '/openemr-narrow-test-' . bin2hex(random_bytes(4));
        mkdir($tmpSite . '/documents/logs_and_misc', 0700, true);
        \OpenEMR\Common\Logging\Audit\AuditDatabaseCredential::create('oe_audit_1234567890ab', 'deadbeef0123456789abcdef0123456789abcdef01234567')->write($tmpSite);

        $bag = OEGlobalsBag::getInstance();
        $hadSite = $bag->has('OE_SITE_DIR');
        $prevSite = $hadSite ? $bag->get('OE_SITE_DIR') : null;
        $executed = [];
        try {
            $bag->set('OE_SITE_DIR', $tmpSite);
            $command = new AuditAccountNarrowCommand(
                connector: static function (string $db, string $user, string $pass) use (&$executed): array {
                    return [
                        'tables' => ['log', 'log_chain_anchor', 'log_chain_link', 'log_chain_pending', 'log_chain_epoch', 'users'],
                        'grantedTables' => [],
                        'auditHosts' => ['localhost'],
                        'checkGlobalPrivileges' => static fn (): array => [],
                        'execute' => static function (string $sql) use (&$executed): void {
                            $executed[] = $sql;
                        },
                        'close' => static function (): void {
                        },
                    ];
                },
                optionsReader: static fn (string $siteDir): DatabaseConnectionOptions => new DatabaseConnectionOptions(
                    dbname: 'openemr',
                    host: '127.0.0.1',
                    port: 3306,
                    user: 'app',
                    password: 'secret',
                ),
            );

            $tester = new CommandTester($command);
            $status = $tester->execute(['--site' => basename($tmpSite), '--app-host' => 'localhost', '--apply' => true]);

            self::assertSame(Command::SUCCESS, $status);
            $joined = implode("\n", $executed);
            self::assertStringContainsString("GRANT SELECT, INSERT, UPDATE ON `openemr`.`log_chain_anchor` TO 'oe_audit_1234567890ab'@'localhost'", $joined);
            self::assertStringContainsString("GRANT SELECT, INSERT ON `openemr`.`log_chain_link` TO 'oe_audit_1234567890ab'@'localhost'", $joined);
            self::assertStringContainsString("GRANT SELECT, INSERT, DELETE ON `openemr`.`log_chain_pending` TO 'oe_audit_1234567890ab'@'localhost'", $joined);
            self::assertStringContainsString("GRANT SELECT ON `openemr`.`log_chain_epoch` TO 'oe_audit_1234567890ab'@'localhost'", $joined);
        } finally {
            if ($hadSite) {
                $bag->set('OE_SITE_DIR', $prevSite);
            } else {
                $bag->remove('OE_SITE_DIR');
            }
            @unlink($tmpSite . '/documents/logs_and_misc/audit-db.php');
            @rmdir($tmpSite . '/documents/logs_and_misc');
            @rmdir($tmpSite . '/documents');
            @rmdir($tmpSite);
        }
    }

    public function testFailsClosedWhenStoredAuditCredentialHasNoMysqlUserAccount(): void
    {
        $tmpSite = sys_get_temp_dir() . '/openemr-narrow-missing-' . bin2hex(random_bytes(4));
        mkdir($tmpSite . '/documents/logs_and_misc', 0700, true);
        \OpenEMR\Common\Logging\Audit\AuditDatabaseCredential::create('oe_audit_missing00000', 'deadbeef0123456789abcdef0123456789abcdef01234567')->write($tmpSite);

        $bag = OEGlobalsBag::getInstance();
        $hadSite = $bag->has('OE_SITE_DIR');
        $prevSite = $hadSite ? $bag->get('OE_SITE_DIR') : null;
        $executed = [];
        try {
            $bag->set('OE_SITE_DIR', $tmpSite);
            $command = new AuditAccountNarrowCommand(
                connector: static function (string $db, string $user, string $pass) use (&$executed): array {
                    return [
                        'tables' => ['log', 'users'],
                        'grantedTables' => [],
                        'auditHosts' => [],
                        'checkGlobalPrivileges' => static fn (): array => [],
                        'execute' => static function (string $sql) use (&$executed): void {
                            $executed[] = $sql;
                        },
                        'close' => static function (): void {
                        },
                    ];
                },
                optionsReader: static fn (string $siteDir): DatabaseConnectionOptions => new DatabaseConnectionOptions(
                    dbname: 'openemr',
                    host: '127.0.0.1',
                    port: 3306,
                    user: 'app',
                    password: 'secret',
                ),
            );

            $tester = new CommandTester($command);
            $status = $tester->execute(['--site' => basename($tmpSite), '--app-host' => 'localhost', '--apply' => true]);

            self::assertSame(Command::FAILURE, $status);
            self::assertSame([], $executed);
            self::assertStringContainsString('no matching account was found in mysql.user', $tester->getDisplay());
        } finally {
            if ($hadSite) {
                $bag->set('OE_SITE_DIR', $prevSite);
            } else {
                $bag->remove('OE_SITE_DIR');
            }
            @unlink($tmpSite . '/documents/logs_and_misc/audit-db.php');
            @rmdir($tmpSite . '/documents/logs_and_misc');
            @rmdir($tmpSite . '/documents');
            @rmdir($tmpSite);
        }
    }

    public function testRefusesBeforeConnectingWhenCredentialExistsButCannotBeRead(): void
    {
        $tmpSite = sys_get_temp_dir() . '/openemr-narrow-unreadable-' . bin2hex(random_bytes(4));
        mkdir($tmpSite . '/documents/logs_and_misc', 0700, true);
        // An invalid/empty audit-db.php makes AuditDatabaseCredential::read() return null even as root.
        $credFile = $tmpSite . '/documents/logs_and_misc/audit-db.php';
        file_put_contents($credFile, "<?php\nreturn [];\n");
        chmod($credFile, 0600);

        $bag = OEGlobalsBag::getInstance();
        $hadSite = $bag->has('OE_SITE_DIR');
        $prevSite = $hadSite ? $bag->get('OE_SITE_DIR') : null;
        $connected = false;
        try {
            $bag->set('OE_SITE_DIR', $tmpSite);
            $command = new AuditAccountNarrowCommand(
                connector: static function () use (&$connected): array {
                    $connected = true;
                    return [
                        'tables' => ['log', 'users'],
                        'execute' => static function (string $sql): void {
                        },
                        'close' => static function (): void {
                        },
                    ];
                },
                optionsReader: static fn (string $dir): DatabaseConnectionOptions => new DatabaseConnectionOptions(
                    dbname: 'openemr',
                    host: '127.0.0.1',
                    port: 3306,
                    user: 'app',
                    password: 'secret',
                ),
            );

            $tester = new CommandTester($command);
            $status = $tester->execute(['--site' => basename($tmpSite), '--app-host' => 'localhost', '--apply' => true]);

            self::assertSame(Command::FAILURE, $status);
            self::assertFalse($connected, 'Must fail before opening a database session or changing grants.');
            $display = \Composer\Pcre\Preg::replace('/\s+/', ' ', $tester->getDisplay());
            self::assertStringContainsString('exists but could not be read', $display);
            self::assertStringContainsString('owned by ', $display);
            self::assertStringContainsString('Re-run this command as ', $display);
        } finally {
            if ($hadSite) {
                $bag->set('OE_SITE_DIR', $prevSite);
            } else {
                $bag->remove('OE_SITE_DIR');
            }
            @unlink($credFile);
            @rmdir($tmpSite . '/documents/logs_and_misc');
            @rmdir($tmpSite . '/documents');
            @rmdir($tmpSite);
        }
    }

    public function testReportsWhenNoAuditCredentialFileExists(): void
    {
        $tmpSite = sys_get_temp_dir() . '/openemr-narrow-nocred-' . bin2hex(random_bytes(4));
        mkdir($tmpSite, 0700, true);
        $bag = OEGlobalsBag::getInstance();
        $hadSite = $bag->has('OE_SITE_DIR');
        $prevSite = $hadSite ? $bag->get('OE_SITE_DIR') : null;
        try {
            $bag->set('OE_SITE_DIR', $tmpSite);
            $command = new AuditAccountNarrowCommand(
                connector: static fn (): array => [
                    'tables' => ['log', 'users'],
                    'grantedTables' => [],
                    'execute' => static function (string $sql): void {
                    },
                    'close' => static function (): void {
                    },
                ],
                optionsReader: static fn (string $dir): DatabaseConnectionOptions => new DatabaseConnectionOptions(
                    dbname: 'openemr',
                    host: '127.0.0.1',
                    port: 3306,
                    user: 'app',
                    password: 'secret',
                ),
            );

            $tester = new CommandTester($command);
            $status = $tester->execute(['--site' => basename($tmpSite), '--app-host' => 'localhost', '--apply' => true]);

            self::assertSame(Command::SUCCESS, $status);
            $display = \Composer\Pcre\Preg::replace('/\s+/', ' ', $tester->getDisplay());
            self::assertStringContainsString('No audit database credential file was found', $display);
            self::assertStringContainsString('audit account was updated', $display);
        } finally {
            if ($hadSite) {
                $bag->set('OE_SITE_DIR', $prevSite);
            } else {
                $bag->remove('OE_SITE_DIR');
            }
            @rmdir($tmpSite);
        }
    }

    /**
     * @return array<string, array{string, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function grantLineProvider(): array
    {
        $to = ' TO `app`@`localhost`';

        return [
            'update on some columns' => ['GRANT SELECT, UPDATE (`comments`, `user`) ON `open_emr`.`log`' . $to, ['UPDATE']],
            'escaped database name' => ['GRANT DROP, ALTER ON `open\\_emr`.*' . $to, ['DROP', 'ALTER']],
            'wildcard database name' => ['GRANT TRIGGER ON `open%`.*' . $to, ['TRIGGER']],
            'everything on the database' => ['GRANT ALL PRIVILEGES ON `open_emr`.*' . $to, ['ALL PRIVILEGES']],
            'table grant with grant option' => ['GRANT DROP ON `open_emr`.`log`' . $to . ' WITH GRANT OPTION', ['DROP']],
            'server-wide through a role' => ['GRANT SUPER, CREATE USER ON *.* TO `ops`', ['SUPER', 'CREATE USER']],
            'the narrowed grants' => ['GRANT SELECT, INSERT, CREATE, ALTER ROUTINE, EVENT ON `open_emr`.*' . $to, []],
            'insert on some columns' => ['GRANT INSERT (`comments`) ON `open_emr`.`log`' . $to, []],
            'another database' => ['GRANT ALL PRIVILEGES ON `open\\_emr2`.*' . $to, []],
            'an underscore in the site name is not a wildcard' => ['GRANT DROP ON `openXemr`.*' . $to, []],
            'a table that is not an audit table' => ['GRANT UPDATE, DELETE, DROP ON `open_emr`.`users`' . $to, []],
            'a role by itself' => ['GRANT `ops`' . $to, []],
            'proxy' => ["GRANT PROXY ON ''@'%'" . $to . ' WITH GRANT OPTION', []],
        ];
    }

    public function testFindGrantedRolesListsOnlyRoleGrants(): void
    {
        $to = ' TO `app`@`localhost`';
        $lines = [
            'GRANT USAGE ON *.*' . $to,
            'GRANT `ops`,`audit_reader`@`%`' . $to,
            "GRANT PROXY ON ''@'%'" . $to . ' WITH GRANT OPTION',
            'GRANT SELECT ON `open_emr`.*' . $to,
        ];

        self::assertSame(['`ops`', '`audit_reader`@`%`'], AuditAccountNarrowCommand::findGrantedRoles($lines));
    }

    public function testFindInactiveRolesComparesRoleNamesOnBothServers(): void
    {
        $granted = ['`ops`', '`audit_reader`@`%`'];

        self::assertSame($granted, AuditAccountNarrowCommand::findInactiveRoles($granted, ''));
        self::assertSame($granted, AuditAccountNarrowCommand::findInactiveRoles($granted, 'NONE'));
        // MariaDB names the bare role, MySQL the quoted role and host.
        self::assertSame(['`audit_reader`@`%`'], AuditAccountNarrowCommand::findInactiveRoles($granted, 'ops'));
        self::assertSame(['`ops`'], AuditAccountNarrowCommand::findInactiveRoles($granted, '`audit_reader`@`%`'));
        self::assertSame([], AuditAccountNarrowCommand::findInactiveRoles($granted, '`ops`@`%`,`audit_reader`@`%`'));
    }

    /**
     * @param list<string> $privileges
     */
    #[DataProvider('grantLineProvider')]
    public function testFindForbiddenGrants(string $line, array $privileges): void
    {
        $found = AuditAccountNarrowCommand::findForbiddenGrants([$line], 'open_emr', ['log']);

        self::assertCount(count($privileges), $found, implode('; ', $found));
        foreach ($privileges as $index => $privilege) {
            self::assertStringStartsWith('SHOW GRANTS allows ' . $privilege . ' on ', $found[$index]);
        }
    }
}
