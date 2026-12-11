<?php

/**
 * ExternalIdentityRepository against a real database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Auth\Oidc;

use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityRepository;
use OpenEMR\Common\Auth\Oidc\Token\OidcTokenValidator;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use PHPUnit\Framework\TestCase;

final class ExternalIdentityRepositoryTest extends TestCase
{
    private const ISSUER = 'https://oidc-identity-test.example';
    private const USER_ID = 990001;
    private const OTHER_USER_ID = 990002;

    private ExternalIdentityRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new ExternalIdentityRepository();
        $this->deleteTestRows();
    }

    protected function tearDown(): void
    {
        $this->deleteTestRows();
    }

    public function testFindsALink(): void
    {
        self::assertNull($this->repository->findByExternal(self::ISSUER, 'subject'));
        self::link(self::USER_ID, self::ISSUER, 'subject', 'a@example.com');

        self::assertEquals(
            new ExternalIdentityMapping(self::USER_ID, self::ISSUER, 'subject', 'a@example.com'),
            $this->repository->findByExternal(self::ISSUER, 'subject'),
        );
    }

    public function testSubjectsThatDifferOnlyInCaseAreDistinct(): void
    {
        self::link(self::USER_ID, self::ISSUER, 'Subject');

        self::assertNull($this->repository->findByExternal(self::ISSUER, 'subject'));
    }

    public function testTheSameSubjectAtAnotherIssuerIsAnotherIdentity(): void
    {
        self::link(self::USER_ID, self::ISSUER, 'subject');

        self::assertNull($this->repository->findByExternal(self::ISSUER . '/other', 'subject'));
    }

    public function testAnIdentityLinksToOneUser(): void
    {
        self::link(self::USER_ID, self::ISSUER, 'subject');

        $this->expectException(SqlQueryException::class);
        self::link(self::OTHER_USER_ID, self::ISSUER, 'subject');
    }

    public function testAUserHasOneLink(): void
    {
        self::link(self::USER_ID, self::ISSUER, 'subject');

        $this->expectException(SqlQueryException::class);
        self::link(self::USER_ID, self::ISSUER, 'second-subject');
    }

    public function testReplayRecordsHoldTheLongestIssuer(): void
    {
        $issuer = self::ISSUER . '/' . str_repeat('i', OidcTokenValidator::MAX_ISSUER_LENGTH - strlen(self::ISSUER) - 1);
        $repository = new JWTRepository();

        self::assertTrue($repository->saveJwtHistory('oidc-identity-test-jti', $issuer, time() + 3600));
        self::assertCount(1, $repository->getClientJwtGrantHistory($issuer, 'oidc-identity-test-jti'));
    }

    private static function link(int $userId, string $issuer, string $externalId, ?string $email = null): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `oidc_external_identity` (`user_id`, `issuer`, `external_id`, `email`) VALUES (?, ?, ?, ?)',
            [$userId, $issuer, $externalId, $email],
            true,
        );
    }

    private function deleteTestRows(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM `oidc_external_identity` WHERE `user_id` IN (?, ?)',
            [self::USER_ID, self::OTHER_USER_ID],
        );
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM `jwt_grant_history` WHERE `client_id` LIKE ?',
            [self::ISSUER . '%'],
        );
    }
}
