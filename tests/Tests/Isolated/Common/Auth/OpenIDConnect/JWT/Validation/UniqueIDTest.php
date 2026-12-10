<?php

/**
 * Isolated tests for the UniqueID jti constraint.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\OpenIDConnect\JWT\Validation;

use DateTimeImmutable;
use Lcobucci\Clock\FrozenClock;
use Lcobucci\JWT\Token;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\Token\Plain;
use Lcobucci\JWT\Token\Signature;
use Lcobucci\JWT\Validation\ConstraintViolation;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\Validation\UniqueID;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class UniqueIDTest extends TestCase
{
    private const NOW = '2026-05-05T10:00:00+00:00';
    private const CLIENT_ID = 'client-1';

    public function testLooksUpTheIssuersJtiAtTheCurrentTimeNotTheTokenExpiry(): void
    {
        // A reused token's stored jti_exp equals its exp claim, so a lookup
        // keyed on exp ("jti_exp > exp") would miss the stored record.
        $now = new DateTimeImmutable(self::NOW);
        $repository = $this->createMock(JWTRepository::class);
        $repository->expects($this->once())
            ->method('getClientJwtGrantHistory')
            ->with(self::CLIENT_ID, 'jti-1', $now->getTimestamp())
            ->willReturn([]);

        $this->constraint($repository)->assert($this->token(['jti' => 'jti-1']));
    }

    public function testRejectsAJtiTheIssuerHasAlreadyUsed(): void
    {
        $repository = $this->createStub(JWTRepository::class);
        $repository->method('getClientJwtGrantHistory')->willReturn([['jti' => 'jti-2']]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('emergency')
            ->with(
                $this->stringContains('Attempted duplicate usage of JWT token'),
                $this->callback(static fn (array $context): bool => $context['client_id'] === self::CLIENT_ID
                    && $context['jti'] === 'jti-2'),
            );

        $this->expectException(ConstraintViolation::class);
        $this->expectExceptionMessage('jti claim has already been used');
        (new UniqueID($repository, new FrozenClock(new DateTimeImmutable(self::NOW)), $logger))
            ->assert($this->token(['jti' => 'jti-2']));
    }

    /**
     * @return array<string, array{array<non-empty-string, mixed>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function malformedClaimsProvider(): array
    {
        return [
            'no jti' => [[], 'jti claim is required for JWT'],
            'empty jti' => [['jti' => ''], 'jti claim is required for JWT'],
            'integer jti' => [['jti' => 7], 'jti claim is required for JWT'],
            'jti longer than the column' => [
                ['jti' => str_repeat('a', JWTRepository::MAX_JTI_LENGTH + 1)],
                'jti claim is longer than 512 bytes',
            ],
            'no iss' => [['jti' => 'jti-3', 'iss' => null], 'iss claim is required for JWT'],
        ];
    }

    /**
     * @param array<non-empty-string, mixed> $claims
     */
    #[DataProvider('malformedClaimsProvider')]
    public function testRejectsMalformedClaimsWithoutALookup(array $claims, string $message): void
    {
        $repository = $this->createMock(JWTRepository::class);
        $repository->expects($this->never())->method('getClientJwtGrantHistory');

        $this->expectException(ConstraintViolation::class);
        $this->expectExceptionMessage($message);
        $this->constraint($repository)->assert($this->token($claims));
    }

    public function testRejectsATokenItCannotReadClaimsFrom(): void
    {
        $repository = $this->createMock(JWTRepository::class);
        $repository->expects($this->never())->method('getClientJwtGrantHistory');

        $this->expectException(ConstraintViolation::class);
        $this->expectExceptionMessage('jti check requires an unencrypted JWT');
        $this->constraint($repository)->assert($this->createStub(Token::class));
    }

    private function constraint(JWTRepository $repository): UniqueID
    {
        return new UniqueID($repository, new FrozenClock(new DateTimeImmutable(self::NOW)), new NullLogger());
    }

    /**
     * A hand-built token: UniqueID reads only claims, so nothing is signed.
     * An iss of null leaves the claim out.
     *
     * @param array<non-empty-string, mixed> $claims
     */
    private function token(array $claims): Plain
    {
        $claims += ['iss' => self::CLIENT_ID, 'exp' => (new DateTimeImmutable(self::NOW))->modify('+1 hour')];
        $claims = array_filter($claims, static fn (mixed $value): bool => $value !== null);
        return new Plain(
            new DataSet(['typ' => 'JWT', 'alg' => 'RS384'], 'encoded-headers'),
            new DataSet($claims, 'encoded-claims'),
            new Signature('hash-bytes', 'encoded-signature'),
        );
    }
}
