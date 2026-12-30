<?php

/**
 * TokenRevocationService against a real database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Auth\Oidc;

use OpenEMR\Common\Auth\Oidc\Token\TokenRevocationService;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use PHPUnit\Framework\TestCase;

final class TokenRevocationServiceTest extends TestCase
{
    private const PREFIX = 'oidc-revocation-test-';

    /** @var list<string> */
    private array $audited = [];

    protected function setUp(): void
    {
        $this->deleteTestRows();
    }

    protected function tearDown(): void
    {
        $this->deleteTestRows();
    }

    public function testARevokedKeyIsReportedRevoked(): void
    {
        $service = $this->service();

        self::assertFalse($service->isRevoked(self::PREFIX . 'key'));
        $service->revoke(self::PREFIX . 'key', new \DateTimeImmutable('+1 hour'));

        self::assertTrue($service->isRevoked(self::PREFIX . 'key'));
        self::assertSame(['OIDC token revoked: ' . self::PREFIX . 'key'], $this->audited);
    }

    public function testRevokingTwiceStoresOnceAndAuditsBoth(): void
    {
        $service = $this->service();

        $service->revoke(self::PREFIX . 'twice', new \DateTimeImmutable('+1 hour'));
        $service->revoke(self::PREFIX . 'twice', new \DateTimeImmutable('+1 hour'));

        self::assertCount(2, $this->audited);
        self::assertCount(1, QueryUtils::fetchRecords(
            'SELECT `id` FROM `oidc_token_revocation` WHERE `jti` LIKE ?',
            [self::PREFIX . '%'],
        ));
    }

    public function testKeysThatDifferOnlyInCaseAreDistinct(): void
    {
        $service = $this->service();

        $service->revoke(self::PREFIX . 'MixedCase', new \DateTimeImmutable('+1 hour'));

        self::assertFalse($service->isRevoked(self::PREFIX . 'mixedcase'));
    }

    public function testAKeyAsLongAsTheColumnIsStoredWhole(): void
    {
        $key = self::PREFIX . str_repeat('k', TokenRevocationService::MAX_KEY_LENGTH - strlen(self::PREFIX));
        $service = $this->service();

        $service->revoke($key, new \DateTimeImmutable('+1 hour'));

        self::assertTrue($service->isRevoked($key));
        self::assertFalse($service->isRevoked(substr($key, 0, -1)));
    }

    public function testAKeyLongerThanTheColumnIsRefused(): void
    {
        $this->expectException(\DomainException::class);

        $this->service()->revoke(
            self::PREFIX . str_repeat('k', TokenRevocationService::MAX_KEY_LENGTH),
            new \DateTimeImmutable('+1 hour'),
        );
    }

    private function service(): TokenRevocationService
    {
        $auditLogger = $this->createMock(EventAuditLogger::class);
        $auditLogger->method('newEvent')->willReturnCallback(
            function (string $event, string $user, string $group, int $success, string $comment): void {
                $this->audited[] = $comment;
            },
        );

        return new TokenRevocationService($auditLogger);
    }

    private function deleteTestRows(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM `oidc_token_revocation` WHERE `jti` LIKE ?',
            [self::PREFIX . '%'],
        );
    }
}
