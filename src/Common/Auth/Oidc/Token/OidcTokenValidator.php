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
    /**
     * jwt_grant_history.client_id of every ID token's replay record. OAuth
     * client ids are base64url, which has no colon, so no client can record
     * a key here first and block a user's sign-in.
     */
    public const REPLAY_CLIENT_ID = 'oidc:id-token';

    private const JTI_KEY_PREFIX = 'oidc-jti:';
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

        // OIDC Core requires iat; without it the token's age can't be checked.
        $iat = $token->claims()->get('iat');
        if (!$iat instanceof \DateTimeImmutable) {
            throw new OidcTokenValidationException('ID token has no iat claim');
        }
        $oldestIat = $this->clock->now()->getTimestamp() - $parameters->maxTokenAgeSeconds;
        if ($iat->getTimestamp() < $oldestIat) {
            throw new OidcTokenValidationException('ID token was issued too long ago');
        }

        $replayKey = self::replayKey($token, $parameters->expectedIssuer, $iat);
        if ($this->revocationChecker->isRevoked($replayKey)) {
            throw new OidcTokenValidationException('ID token has been revoked');
        }
        // Keep the record until the token stops passing the time checks, so the
        // purge can't forget a use while the clock skew still accepts the token.
        $acceptedUntil = $exp->getTimestamp() + $parameters->clockSkewSeconds;
        if (!$this->jwtRepository->saveJwtHistory($replayKey, self::REPLAY_CLIENT_ID, $acceptedUntil)) {
            throw new OidcTokenValidationException('ID token has already been used');
        }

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
     * A hash of the issuer with the token's jti or, for providers that omit
     * jti, with its subject and iat. Replay records and revocations both use
     * it, so two issuers' tokens never share a key, whatever their case.
     *
     * @return non-empty-string
     * @throws OidcTokenValidationException when the jti is too long, or the token has no jti and no sub
     */
    private static function replayKey(UnencryptedToken $token, string $issuer, \DateTimeImmutable $iat): string
    {
        $jti = $token->claims()->get('jti');
        if (is_string($jti) && $jti !== '') {
            if (strlen($jti) > JWTRepository::MAX_JTI_LENGTH) {
                throw new OidcTokenValidationException('ID token jti is too long');
            }
            // The issuer's fixed-length digest keeps issuer and jti from running together.
            return self::JTI_KEY_PREFIX . hash('sha256', hash('sha256', $issuer, true) . $jti);
        }

        $sub = $token->claims()->get('sub');
        if (!is_string($sub) || $sub === '') {
            throw new OidcTokenValidationException('ID token has no jti, and no sub to derive a replay key');
        }

        return self::SYNTHETIC_KEY_PREFIX . hash('sha256', $issuer . '|' . $sub . '|' . $iat->getTimestamp());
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
