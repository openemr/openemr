<?php

/**
 * Every token save must observe the user's token version at capture time.
 *
 * Each case captures the user's token_version, then bumps it (as a password change
 * would), and confirms that a subsequent token save is rejected.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Unit\Common\Auth\OpenIDConnect\Repositories;

use OpenEMR\Common\Auth\OpenIDConnect\Repositories\UserTokenVersionGuard;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class UserTokenVersionGuardTest extends TestCase
{
    private const USER_UUID = 'user-token-version-test-uuid';

    /**
     * @return array<string, array{string, bool}>
     */
    public static function scenarioProvider(): array
    {
        return [
            'revoke before save blocks' => [self::USER_UUID, true],
            'no revoke before save allows' => [self::USER_UUID, false],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO users (id, username, uuid, user_token_version) VALUES (?, ?, ?, ?)',
            ['user-token-version-test-id', 'usertvtest', self::USER_UUID, 0]
        );
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE id = ?', ['user-token-version-test-id']);
        UserTokenVersionGuard::clearCapture(self::USER_UUID);
    }

    #[DataProvider('scenarioProvider')]
    public function testUserTokenVersionGate(string $userUuid, bool $revokeBeforeSave): void
    {
        // Capture the version before any revocation.
        UserTokenVersionGuard::capture($userUuid);

        if ($revokeBeforeSave) {
            // Simulate a password change or admin revocation: bump the version.
            QueryUtils::sqlStatementThrowException(
                'UPDATE users SET user_token_version = user_token_version + 1 WHERE uuid = ?',
                [$userUuid]
            );
        }

        $saved = false;
        try {
            UserTokenVersionGuard::runUnlessRevoked($userUuid, static function () use (&$saved): void {
                $saved = true;
            });
        } catch (\League\OAuth2\Server\Exception\OAuthServerException) {
            // Expected when revoked before save.
        }

        if ($revokeBeforeSave) {
            self::assertFalse($saved, 'Token save should be blocked after revocation');
        } else {
            self::assertTrue($saved, 'Token save should succeed when no revocation occurred');
        }
    }
}
