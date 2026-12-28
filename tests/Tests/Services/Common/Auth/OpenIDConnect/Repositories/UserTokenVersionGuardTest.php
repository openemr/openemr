<?php

/**
 * Every token save must observe the user's token version at capture time.
 *
 * Each case captures the user's token_version, then bumps it (as a password change
 * would), and confirms that a subsequent token save is rejected.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 MR. Cyber Pulse
 * @author    Harsh Saini (mrcyberharsh)
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Auth\OpenIDConnect\Repositories;

use OpenEMR\Common\Auth\OpenIDConnect\Repositories\UserTokenVersionGuard;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class UserTokenVersionGuardTest extends TestCase
{
    private string $userUuid;

    /**
     * @return array<string, array{string, bool}>
     */
    public static function scenarioProvider(): array
    {
        return [
            'revoke before save blocks' => [true],
            'no revoke before save allows' => [false],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->userUuid = Uuid::uuid4()->toString();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO users (username, uuid, user_token_version) VALUES (?, ?, ?)',
            ['usertvtest', $this->userUuid, 0]
        );
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE uuid = ?', [$this->userUuid]);
        UserTokenVersionGuard::clearCapture($this->userUuid);
    }

    #[DataProvider('scenarioProvider')]
    public function testUserTokenVersionGate(bool $revokeBeforeSave): void
    {
        // Capture the version before any revocation.
        UserTokenVersionGuard::capture($this->userUuid);

        if ($revokeBeforeSave) {
            // Simulate a password change or admin revocation: bump the version.
            QueryUtils::sqlStatementThrowException(
                'UPDATE users SET user_token_version = user_token_version + 1 WHERE uuid = ?',
                [$this->userUuid]
            );
        }

        $saved = false;
        try {
            UserTokenVersionGuard::runUnlessRevoked($this->userUuid, static function () use (&$saved): void {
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
