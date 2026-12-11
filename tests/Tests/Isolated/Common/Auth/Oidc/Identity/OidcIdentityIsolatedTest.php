<?php

/**
 * Isolated tests for MinimalClaimMapper, NormalizedIdentity and ExternalIdentityMapping.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\Oidc\Identity;

use OpenEMR\Common\Auth\Oidc\Identity\ClaimMappingException;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use OpenEMR\Common\Auth\Oidc\Identity\MinimalClaimMapper;
use OpenEMR\Common\Auth\Oidc\Identity\NormalizedIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OidcIdentityIsolatedTest extends TestCase
{
    #[Test]
    public function mapsTheStandardClaims(): void
    {
        $identity = (new MinimalClaimMapper())->map([
            'sub' => 'subject',
            'iss' => 'https://idp.example',
            'email' => 'a@example.com',
            'email_verified' => true,
        ]);

        self::assertEquals(new NormalizedIdentity('subject', 'https://idp.example', 'a@example.com', true), $identity);
    }

    #[Test]
    public function leavesOptionalClaimsEmpty(): void
    {
        $identity = (new MinimalClaimMapper())->map([
            'sub' => 'subject',
            'iss' => 'https://idp.example',
            'email' => 7,
            'email_verified' => 'true',
        ]);

        self::assertSame('', $identity->email);
        self::assertFalse($identity->emailVerified);
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[Test]
    #[DataProvider('incompleteClaims')]
    public function requiresSubAndIss(array $claims, bool $supported, string $missing): void
    {
        $mapper = new MinimalClaimMapper();
        self::assertSame($supported, $mapper->supports($claims));

        $this->expectException(ClaimMappingException::class);
        $this->expectExceptionMessage('Required claim ' . $missing . ' is missing or empty');

        $mapper->map($claims);
    }

    /**
     * @return array<string, array{array<string, mixed>, bool, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function incompleteClaims(): array
    {
        return [
            'no sub' => [['iss' => 'https://idp.example'], false, 'sub'],
            'empty sub' => [['sub' => '', 'iss' => 'https://idp.example'], true, 'sub'],
            'no iss' => [['sub' => 'subject'], false, 'iss'],
            'iss not a string' => [['sub' => 'subject', 'iss' => 1], false, 'iss'],
        ];
    }

    #[Test]
    public function identityNeedsSubjectAndIssuer(): void
    {
        $this->expectException(\DomainException::class);
        new NormalizedIdentity('subject', '');
    }

    #[Test]
    public function identityNeedsASubject(): void
    {
        $this->expectException(\DomainException::class);
        new NormalizedIdentity('', 'https://idp.example');
    }

    #[Test]
    public function readsAMappingFromADatabaseRow(): void
    {
        $mapping = ExternalIdentityMapping::fromDatabaseRow([
            'user_id' => '42',
            'issuer' => 'https://idp.example',
            'external_id' => 'subject',
            'email' => null,
        ]);

        self::assertEquals(new ExternalIdentityMapping(42, 'https://idp.example', 'subject'), $mapping);
    }

    /**
     * @param array<string, mixed> $row
     */
    #[Test]
    #[DataProvider('malformedRows')]
    public function rejectsAMalformedRow(array $row): void
    {
        $this->expectException(\DomainException::class);
        ExternalIdentityMapping::fromDatabaseRow($row);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function malformedRows(): array
    {
        $row = ['user_id' => 42, 'issuer' => 'https://idp.example', 'external_id' => 'subject', 'email' => 'a@b.c'];

        return [
            'user_id not numeric' => [['user_id' => '4x'] + $row],
            'user_id missing' => [array_diff_key($row, ['user_id' => true])],
            'user_id zero' => [['user_id' => 0] + $row],
            'issuer missing' => [array_diff_key($row, ['issuer' => true])],
            'issuer empty' => [['issuer' => ''] + $row],
            'external_id missing' => [array_diff_key($row, ['external_id' => true])],
            'external_id empty' => [['external_id' => ''] + $row],
        ];
    }
}
