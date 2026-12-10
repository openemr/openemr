<?php

/**
 * Validates OIDC ID tokens from an external identity provider.
 *
 * Checks, in order: the signing algorithm, the signature against the
 * provider's JWKS, issuer, audience, the exp/nbf/iat window, the token's age,
 * revocation, and replay. Then maps the claims to a NormalizedIdentity.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Token;

use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Exception as JwtException;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Signer\Rsa\Sha384;
use Lcobucci\JWT\Signer\Rsa\Sha512;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\PermissiveValidAt;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use Lcobucci\JWT\Validation\Validator;
use OpenEMR\Common\Auth\Oidc\Identity\ClaimMapperInterface;
use OpenEMR\Common\Auth\Oidc\Identity\ClaimMappingException;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JWKValidatorException;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use Psr\Clock\ClockInterface;

final readonly class OidcTokenValidator
{
    /** Longest issuer jwt_grant_history.client_id holds; the validator records replays under the issuer. */
    public const MAX_ISSUER_LENGTH = 255;

    private const SYNTHETIC_KEY_PREFIX = 'oidc-synthetic:';

    public function __construct(
        private JwksSigningKeyProvider $signingKeys,
        private ClaimMapperInterface $claimMapper,
        private ClockInterface $clock,
        private JWTRepository $jwtRepository,
        private TokenRevocationCheckerInterface $revocationChecker,
    ) {
    }

    /**
     * Each token validates once: a second call with the same token fails as a replay.
     *
     * @throws OidcTokenValidationException
     */
    public function validate(string $idToken, string $jwksUri, OidcValidationParameters $parameters): ValidatedToken
    {
        $token = self::parse($idToken);

        $alg = $token->headers()->get('alg');
        if (!is_string($alg) || !in_array($alg, $parameters->allowedAlgorithms, true)) {
            throw new OidcTokenValidationException('ID token uses an algorithm that is not allowed');
        }
        $signer = self::signerFor($alg);

        $kid = $token->headers()->get('kid');
        if (!is_string($kid) || $kid === '') {
            throw new OidcTokenValidationException('ID token has no kid header');
        }

        try {
            $publicKey = $this->signingKeys->getSigningKey($jwksUri, $kid, $signer->algorithmId());
        } catch (JWKValidatorException $e) {
            throw new OidcTokenValidationException('Failed to retrieve the signing key', 0, $e);
        }

        $validAt = new PermissiveValidAt($this->clock, new \DateInterval('PT' . $parameters->clockSkewSeconds . 'S'));
        try {
            (new Validator())->assert(
                $token,
                new SignedWith($signer, $publicKey),
                new IssuedBy($parameters->expectedIssuer),
                new PermittedFor($parameters->expectedAudience),
                $validAt,
            );
        } catch (RequiredConstraintsViolated $e) {
            throw new OidcTokenValidationException('ID token failed validation', 0, $e);
        }

        // PermissiveValidAt requires exp; this narrows its type for the replay record.
        $exp = $token->claims()->get('exp');
        if (!$exp instanceof \DateTimeImmutable) {
            throw new OidcTokenValidationException('ID token has no exp claim');
        }

        $iat = $token->claims()->get('iat');
        $oldestIat = $this->clock->now()->getTimestamp() - $parameters->maxTokenAgeSeconds;
        if ($iat instanceof \DateTimeInterface && $iat->getTimestamp() < $oldestIat) {
            throw new OidcTokenValidationException('ID token was issued too long ago');
        }

        $replayKey = self::replayKey($token, $parameters->expectedIssuer);
        if ($this->revocationChecker->isRevoked($replayKey)) {
            throw new OidcTokenValidationException('ID token has been revoked');
        }
        $this->recordUse($replayKey, $parameters->expectedIssuer, $exp);

        $claims = self::claimsOf($token);
        if (!$this->claimMapper->supports($claims)) {
            throw new OidcTokenValidationException('Claim mapper does not support this token');
        }
        try {
            $identity = $this->claimMapper->map($claims);
        } catch (ClaimMappingException $e) {
            throw new OidcTokenValidationException('Failed to map the token claims to an identity', 0, $e);
        }

        $jti = $token->claims()->get('jti');

        return new ValidatedToken(
            identity: $identity,
            claims: $claims,
            expiresAt: $exp,
            jti: is_string($jti) && $jti !== '' ? $jti : null,
            revocationKey: $replayKey,
        );
    }

    /**
     * @throws OidcTokenValidationException
     */
    private static function parse(string $idToken): UnencryptedToken
    {
        if ($idToken === '') {
            throw new OidcTokenValidationException('ID token is empty');
        }
        try {
            $token = (new Parser(new JoseEncoder()))->parse($idToken);
        } catch (JwtException $e) {
            throw new OidcTokenValidationException('Failed to parse the ID token', 0, $e);
        }
        if (!$token instanceof UnencryptedToken) {
            throw new OidcTokenValidationException('ID token is not a signed JWT');
        }

        return $token;
    }

    /**
     * @throws OidcTokenValidationException
     */
    private static function signerFor(string $alg): Signer
    {
        return match ($alg) {
            'RS256' => new Sha256(),
            'RS384' => new Sha384(),
            'RS512' => new Sha512(),
            default => throw new OidcTokenValidationException('ID token algorithm has no signer'),
        };
    }

    /**
     * The token's jti, or, for providers that omit jti, a key derived from
     * issuer, subject and iat. Replay records and revocations both use it.
     *
     * @return non-empty-string
     * @throws OidcTokenValidationException when the token has no jti and no iat or sub
     */
    private static function replayKey(UnencryptedToken $token, string $issuer): string
    {
        $jti = $token->claims()->get('jti');
        if (is_string($jti) && $jti !== '') {
            return $jti;
        }

        $iat = $token->claims()->get('iat');
        $sub = $token->claims()->get('sub');
        if (!$iat instanceof \DateTimeInterface || !is_string($sub) || $sub === '') {
            throw new OidcTokenValidationException('ID token has no jti, and no iat and sub to derive a replay key');
        }

        return self::SYNTHETIC_KEY_PREFIX . hash('sha256', $issuer . '|' . $sub . '|' . $iat->getTimestamp());
    }

    /**
     * Records under the issuer rather than an OAuth client id, so an OAuth
     * client cannot record a guessable key first and block a user's sign-in.
     *
     * @throws OidcTokenValidationException when the token was used before
     */
    private function recordUse(string $replayKey, string $issuer, \DateTimeImmutable $exp): void
    {
        if (strlen($replayKey) > JWTRepository::MAX_JTI_LENGTH) {
            throw new OidcTokenValidationException('ID token jti is too long');
        }
        if (strlen($issuer) > self::MAX_ISSUER_LENGTH) {
            throw new OidcTokenValidationException('ID token issuer is too long');
        }
        if (!$this->jwtRepository->saveJwtHistory($replayKey, $issuer, $exp->getTimestamp())) {
            throw new OidcTokenValidationException('ID token has already been used');
        }
    }

    /**
     * @return array<string, mixed> claims, with dates as Unix timestamps
     */
    private static function claimsOf(UnencryptedToken $token): array
    {
        $claims = [];
        foreach ($token->claims()->all() as $name => $value) {
            $claims[$name] = $value instanceof \DateTimeInterface ? $value->getTimestamp() : $value;
        }

        return $claims;
    }
}
