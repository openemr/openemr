<?php

/**
 * Integration tests for the AuthUtils per-IP gate used by sign-ins that do
 * not go through confirmPassword(), such as an OIDC ID token.
 *
 * Uses the real ip_tracking table with a synthetic client IP.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Integration\Common\Auth;

use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuthUtilsExternalLoginTest extends TestCase
{
    private const TEST_IP = '10.88.89.1';
    private const CLEAR_ON_SUCCESS = 'clear_ip_counter_on_auth_success';

    private mixed $originalRemoteAddr = null;
    private mixed $originalForwardedFor = null;
    private bool $originalClearOnSuccess = false;

    protected function setUp(): void
    {
        if (getenv('DISABLE_DATABASE') === '1') {
            self::markTestSkipped('Integration test requires database');
        }

        $this->originalRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
        $this->originalForwardedFor = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = self::TEST_IP;
        unset($_SERVER['HTTP_X_FORWARDED_FOR']);

        $this->originalClearOnSuccess = OEGlobalsBag::getInstance()->getBoolean(self::CLEAR_ON_SUCCESS);
        $this->deleteTestIp();
    }

    protected function tearDown(): void
    {
        $this->restoreServerValue('REMOTE_ADDR', $this->originalRemoteAddr);
        $this->restoreServerValue('HTTP_X_FORWARDED_FOR', $this->originalForwardedFor);
        OEGlobalsBag::getInstance()->set(self::CLEAR_ON_SUCCESS, $this->originalClearOnSuccess ? '1' : '0');

        if (getenv('DISABLE_DATABASE') !== '1') {
            $this->deleteTestIp();
        }
    }

    public function testUnblockedIpIsAllowedAndTracked(): void
    {
        self::assertTrue((new AuthUtils('api'))->isExternalLoginAllowed('OIDC failure'));
        self::assertSame(0, $this->failCounter());
    }

    public function testFailedAttemptIncrementsIpCounter(): void
    {
        (new AuthUtils('api'))->recordFailedAuthChallenge(null);

        self::assertSame(1, $this->failCounter());
    }

    public function testForceBlockedIpIsRefusedAndCounted(): void
    {
        $auth = new AuthUtils('api');
        self::assertTrue($auth->isExternalLoginAllowed('OIDC failure'));
        // Skip the timing-attack delay so the refusal returns at once.
        QueryUtils::sqlStatementThrowException(
            'UPDATE `ip_tracking` SET `ip_force_block` = 1, `ip_no_prevent_timing_attack` = 1 WHERE `ip_string` = ?',
            [self::TEST_IP],
        );

        self::assertFalse($auth->isExternalLoginAllowed('OIDC failure'));
        self::assertSame(1, $this->failCounter());
    }

    /**
     * @return array<string, array{bool, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function clearOnSuccessProvider(): array
    {
        return [
            'clears when the global allows it' => [true, 0],
            'keeps the count otherwise' => [false, 1],
        ];
    }

    #[DataProvider('clearOnSuccessProvider')]
    public function testSuccessClearsCounterOnlyWhenGlobalAllows(bool $clearOnSuccess, int $expectedCount): void
    {
        OEGlobalsBag::getInstance()->set(self::CLEAR_ON_SUCCESS, $clearOnSuccess ? '1' : '0');
        $auth = new AuthUtils('api');
        $auth->recordFailedAuthChallenge(null);

        $auth->recordSuccessfulExternalLogin();

        self::assertSame($expectedCount, $this->failCounter());
    }

    private function failCounter(): int
    {
        $counter = QueryUtils::fetchSingleValue(
            'SELECT `ip_login_fail_counter` FROM `ip_tracking` WHERE `ip_string` = ?',
            'ip_login_fail_counter',
            [self::TEST_IP],
        );
        self::assertIsNumeric($counter, 'ip_tracking should have a row for the test IP');
        return (int) $counter;
    }

    private function deleteTestIp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `ip_tracking` WHERE `ip_string` = ?', [self::TEST_IP]);
    }

    private function restoreServerValue(string $key, mixed $value): void
    {
        if ($value === null) {
            unset($_SERVER[$key]);
            return;
        }
        $_SERVER[$key] = $value;
    }
}
