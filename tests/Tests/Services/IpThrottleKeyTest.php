<?php

/**
 * A manual IP block must hold whatever X-Forwarded-For says, and the
 * per-IP failed-login counter must honor that header only from a
 * configured trusted proxy. PasswordGrantHardeningTest covers rotation.
 *
 * Every address here is from the RFC 5737 documentation ranges, so no
 * real ip_tracking row is touched; setUp and tearDown delete them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\System\EnvironmentVariable;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

final class IpThrottleKeyTest extends TestCase
{
    private const PEER = '192.0.2.10';
    private const LEFT_ENTRY = '198.51.100.1';
    private const CLIENT = '203.0.113.7';

    /**
     * Saved verbatim and restored verbatim; never indexed.
     *
     * @var array<mixed>
     */
    private array $savedServer = [];
    private bool $hadTrustedProxies = false;
    private string $savedTrustedProxies = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedServer = $_SERVER;
        $globals = OEGlobalsBag::getInstance();
        $this->hadTrustedProxies = $globals->has('trusted_proxies');
        $this->savedTrustedProxies = $globals->getString('trusted_proxies');
        $globals->set('trusted_proxies', '');
        $_SERVER['REMOTE_ADDR'] = self::PEER;
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);
        $this->deleteTestRows();
    }

    protected function tearDown(): void
    {
        $this->deleteTestRows();
        $_SERVER = $this->savedServer;
        $globals = OEGlobalsBag::getInstance();
        if ($this->hadTrustedProxies) {
            $globals->set('trusted_proxies', $this->savedTrustedProxies);
        } else {
            $globals->remove('trusted_proxies');
        }
        parent::tearDown();
    }

    public function testManualBlockHoldsWhateverForwardedForSays(): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `ip_tracking` (`ip_string`, `ip_force_block`, `ip_no_prevent_timing_attack`) VALUES (?, 1, 1)',
            [self::PEER]
        );
        $_SERVER['HTTP_X_FORWARDED_FOR'] = self::LEFT_ENTRY;
        $username = 'admin';

        $password = $this->adminPassword();
        $blocked = (new AuthUtils('api'))->confirmPassword($username, $password);

        QueryUtils::sqlStatementThrowException(
            'UPDATE `ip_tracking` SET `ip_force_block` = 0 WHERE `ip_string` = ?',
            [self::PEER]
        );
        $password = $this->adminPassword();
        $allowed = (new AuthUtils('api'))->confirmPassword($username, $password);

        $this->assertFalse($blocked, 'A manual block on the peer must hold whatever X-Forwarded-For says');
        $this->assertTrue($allowed, 'Control: the same credentials sign in once the block is lifted');
    }

    public function testTrustedProxyCountsAgainstForwardedClient(): void
    {
        OEGlobalsBag::getInstance()->set('trusted_proxies', self::PEER);
        $_SERVER['HTTP_X_FORWARDED_FOR'] = self::LEFT_ENTRY . ', ' . self::CLIENT;

        (new AuthUtils())->recordFailedAuthChallenge(null);

        $this->assertSame(1, $this->readIpCounter(self::CLIENT));
        $this->assertSame(0, $this->readIpCounter(self::PEER), 'The proxy row must not collect the failures of its clients');
        $this->assertSame(0, $this->readIpCounter(self::LEFT_ENTRY), 'Entries left of the client are client-supplied');
    }

    public function testUntrustedPeerCannotForwardAClient(): void
    {
        OEGlobalsBag::getInstance()->set('trusted_proxies', '192.0.2.99');
        $_SERVER['HTTP_X_FORWARDED_FOR'] = self::CLIENT;

        (new AuthUtils())->recordFailedAuthChallenge(null);

        $this->assertSame(1, $this->readIpCounter(self::PEER));
        $this->assertSame(0, $this->readIpCounter(self::CLIENT));
    }

    private function adminPassword(): string
    {
        // Default seed password in the docker test environment.
        $password = EnvironmentVariable::get('OE_PASS');
        return $password !== null && $password !== '' ? $password : 'pass';
    }

    private function readIpCounter(string $ipString): int
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `ip_login_fail_counter` FROM `ip_tracking` WHERE `ip_string` = ?',
            [$ipString]
        );
        $value = is_array($row) ? ($row['ip_login_fail_counter'] ?? 0) : 0;
        return is_numeric($value) ? (int) $value : 0;
    }

    private function deleteTestRows(): void
    {
        foreach (['192.0.2.%', '198.51.100.%', '203.0.113.%'] as $range) {
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `ip_tracking` WHERE `ip_string` LIKE ?',
                [$range]
            );
        }
    }
}
