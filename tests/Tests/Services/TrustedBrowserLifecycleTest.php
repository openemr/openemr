<?php

/**
 * Exercise the actual MariaDB credential transaction on connection-local fixtures.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use Doctrine\DBAL\Connection;
use OpenEMR\BC\DatabaseConnectionFactory;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Auth\TrustedBrowser;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TrustedBrowserLifecycleTest extends TestCase
{
    private Connection $db;
    private TrustedBrowser $service;
    private string $cookie = '';

    protected function setUp(): void
    {
        $site = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        $this->db = DatabaseConnectionFactory::createDbal(DatabaseConnectionOptions::forSite($site), false);
        $this->service = new TrustedBrowser($this->db, random_bytes(32), 'fixture', function ($name, $value, $options): bool {
            self::assertStringStartsWith('__Host-', $name);
            self::assertTrue($options['secure']);
            self::assertTrue($options['httponly']);
            self::assertSame('Strict', $options['samesite']);
            self::assertSame('/', $options['path']);
            self::assertArrayNotHasKey('domain', $options);
            $this->cookie = $value;
            return true;
        });
        if (!$this->db->fetchOne("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='tb_users_update'")) {
            self::markTestSkipped('Install sql/trusted_browser_lifecycle.sql in the disposable test database.');
        }
        foreach (['login_browser_generation', 'login_trusted_browser', 'login_browser_event', 'users', 'globals',
            'login_mfa_registrations', 'gacl_aro', 'gacl_acl', 'gacl_aco_map', 'gacl_aro_map', 'gacl_aro_groups_map',
            'gacl_groups_aro_map'] as $table) {
            $ddl = $this->db->fetchNumeric("SHOW CREATE TABLE `$table`")[1];
            self::assertStringStartsWith('CREATE TABLE ', $ddl);
            $this->db->executeStatement('CREATE TEMPORARY TABLE ' . substr($ddl, strlen('CREATE TABLE ')));
        }
        $this->db->executeStatement("INSERT INTO users(id,uuid,username,active) VALUES (101,RANDOM_BYTES(16),'browser-test',1)");
        $this->db->executeStatement("INSERT INTO login_mfa_registrations(user_id,name,method,var1) VALUES (101,'fixture','TOTP','test-only')");
        $this->db->executeStatement("INSERT INTO gacl_aro(id,name,section_value,value) VALUES (101,'fixture','users','browser-test')");
        $this->db->executeStatement("INSERT INTO globals(gl_name,gl_index,gl_value) VALUES ('trusted_browser_duration',0,'30d'),('trusted_browser_privileged_duration',0,'off')");
        $this->db->executeStatement('INSERT INTO login_browser_generation VALUES (0,RANDOM_BYTES(16))');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testUseRotatesAndRepeatedValidatorRetiresOnlyItsGrant(): void
    {
        $state = $this->service->offer(101, 'browser-test');
        self::assertTrue($this->service->issue(101, 'browser-test', $state));
        $first = $this->cookie;
        self::assertTrue($this->service->recognize(101, 'browser-test', $first));
        self::assertNotSame($first, $this->cookie);
        self::assertFalse($this->service->recognize(101, 'browser-test', $first));
        self::assertFalse($this->service->recognize(101, 'browser-test', $this->cookie));
        self::assertSame(['issued', 'rotated', 'rotation-conflict'], $this->db->fetchFirstColumn('SELECT action FROM login_browser_event ORDER BY id'));
    }

    public function testAccountWideRevocationInvalidatesAnOutstandingOffer(): void
    {
        $state = $this->service->offer(101, 'browser-test');
        $this->service->revoke(202, 101, null);
        self::assertSame('202', (string) $this->db->fetchOne("SELECT actor_id FROM login_browser_event WHERE subject_id=101 AND action='revoke-all'"));
        $this->expectException(RuntimeException::class);
        $this->service->issue(101, 'browser-test', $state);
    }

    public function testDelegatedCustomAdminObjectUsesPrivilegedPolicy(): void
    {
        $this->db->executeStatement("INSERT INTO gacl_acl(id,allow,enabled) VALUES (1,1,1)");
        $this->db->executeStatement("INSERT INTO gacl_aco_map(acl_id,section_value,value) VALUES (1,'admin','example_custom_right')");
        $this->db->executeStatement("INSERT INTO gacl_aro_map(acl_id,section_value,value) VALUES (1,'users','browser-test')");
        $this->expectException(RuntimeException::class);
        $this->service->offer(101, 'browser-test');
    }

    public function testIndividualRevocationLeavesOtherBrowserUsable(): void
    {
        $state = $this->service->offer(101, 'browser-test');
        $this->service->issue(101, 'browser-test', $state);
        $first = $this->cookie;
        $this->service->issue(101, 'browser-test', $state);
        $second = $this->cookie;
        [$selector] = explode('.', $first);
        $this->service->revoke(101, 101, $selector);
        self::assertFalse($this->service->recognize(101, 'browser-test', $first));
        self::assertTrue($this->service->recognize(101, 'browser-test', $second));
    }

    public function testEnrollmentDeliveryFailureAtCapacityPreservesExistingDevices(): void
    {
        $key = random_bytes(32);
        $canQueueCookie = true;
        $service = new TrustedBrowser($this->db, $key, 'fixture', static function () use (&$canQueueCookie): bool {
            return $canQueueCookie;
        });
        $state = $service->offer(101, 'browser-test');
        for ($i = 0; $i < 12; ++$i) {
            self::assertTrue($service->issue(101, 'browser-test', $state));
        }
        $query = 'SELECT selector FROM login_trusted_browser WHERE ended IS NULL ORDER BY selector';
        $existing = $this->db->fetchFirstColumn($query);
        $canQueueCookie = false;
        self::assertFalse($service->issue(101, 'browser-test', $state));
        self::assertSame($existing, $this->db->fetchFirstColumn($query));
        self::assertSame('cookie-unavailable', $this->db->fetchOne('SELECT action FROM login_browser_event ORDER BY id DESC LIMIT 1'));

        $canQueueCookie = true;
        self::assertTrue($service->issue(101, 'browser-test', $state));
        $replaced = $this->db->fetchFirstColumn($query);
        self::assertCount(12, $replaced);
        self::assertCount(1, array_diff($existing, $replaced));
    }

    public function testExpiredCredentialCannotStartASession(): void
    {
        $state = $this->service->offer(101, 'browser-test');
        $this->service->issue(101, 'browser-test', $state);
        $this->db->executeStatement('UPDATE login_trusted_browser SET expires=1');
        self::assertFalse($this->service->recognize(101, 'browser-test', $this->cookie));
        self::assertSame('expired', $this->db->fetchOne('SELECT end_reason FROM login_trusted_browser'));
    }
}
