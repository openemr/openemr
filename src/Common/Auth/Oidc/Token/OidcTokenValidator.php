<?php

/**
 * Validates OIDC ID tokens (JWTs).
 *
 * This is the central validation component for external OIDC authentication.
 * Both the web UI flow and the API flow use this class.
 *
 * Validation steps (in order):
 *  1. Parse JWT and extract header (kid, alg)
 *  2. Reject disallowed algorithms (e.g. "none")
 *  3. Resolve signing key from JWKS via JsonWebKeySet (cached + rotation-aware)
 *  4. Verify cryptographic signature
 *  5. Verify iss matches expected issuer
 *  6. Verify aud contains expected client ID
 *  7. Verify exp > current time (with clock skew tolerance)
 *  8. Verify iat is not unreasonably far in the past
 *  9. Reject if jti is in the revocation list (immediate-lockout)
 * 10. Map claims to NormalizedIdentity via ClaimMapperInterface
 * 11. Return ValidatedToken
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Token;

use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Rsa\Sha256 as RsSha256;
use Lcobucci\JWT\Signer\Rsa\Sha384 as RsSha384;
use Lcobucci\JWT\Signer\Rsa\Sha512 as RsSha512;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\Token\Plain;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\PermissiveValidAt;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use Lcobucci\JWT\Validation\Validator;
use OpenEMR\Common\Auth\Oidc\Discovery\OidcUrlValidator;
use OpenEMR\Common\Auth\Oidc\Identity\ClaimMapperInterface;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JsonWebKeySet;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JWKValidatorException;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

readonly class OidcTokenValidator
{
    public function __construct(
        private ClientInterface $httpClient,
        private ClaimMapperInterface $claimMapper,
        private ClockInterface $clock,
        private JWTRepository $jwtRepository,
        private TokenRevocationCheckerInterface $revocationChecker,
        private ?CacheInterface $cache = null,
        private ?LoggerInterface $logger = null,
        private ?OidcUrlValidator $urlValidator = null,
    ) {
    }

    /**
     * Validate an OIDC ID token and return a ValidatedToken on success.
     *
     * @param string $idToken The raw JWT string.
     * @param string $jwksUri The provider's JWKS endpoint URI.
     * @param OidcValidationParameters $parameters Validation configuration.
     * @throws OidcTokenValidationException On any validation failure.
     * @throws \Exception
     */
    public function validate(
        string $idToken,
        string $jwksUri,
        OidcValidationParameters $parameters,
    ): ValidatedToken {
        if ($idToken === '') {
            throw new OidcTokenValidationException('ID token is empty');
        }

        // Step 1: Parse the JWT
        try {
            $token = (new Parser(new JoseEncoder()))->parse($idToken);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            throw new OidcTokenValidationException('Failed to parse ID token', 0, $e);
        }

        if (!$token instanceof Plain) {
            throw new OidcTokenValidationException('ID token is not a signed JWT');
        }

        // Step 2: Extract and validate algorithm
        $alg = $token->headers()->get('alg', '');
        if (!is_string($alg) || !in_array($alg, $parameters->allowedAlgorithms, true)) {
            throw new OidcTokenValidationException(
                "Unsupported or disallowed algorithm: " . (is_string($alg) ? $alg : 'unknown'),
            );
        }

        $signer = $this->signerForAlgorithm($alg);

        // Step 3: Get signing key by kid
        $kid = $token->headers()->get('kid', '');
        if (!is_string($kid) || $kid === '') {
            throw new OidcTokenValidationException('ID token missing "kid" header');
        }

        try {
            $jwks = new JsonWebKeySet(
                $this->httpClient,
                $jwksUri,
                null,
                $this->logger,
                $this->cache,
                urlValidator: $this->urlValidator,
            );
            $publicKey = $jwks->getSigningKeyAsPem($kid, $alg);
        } catch (JWKValidatorException $e) {
            throw new OidcTokenValidationException('Failed to retrieve signing key', 0, $e);
        }

        // Step 4-7: Verify signature, issuer, audience, time claims
        $constraints = [
            new SignedWith($signer, $publicKey),
            new IssuedBy($parameters->expectedIssuer),
            new PermittedFor($parameters->expectedAudience),
            // PermissiveValidAt tolerates missing "nbf" claim, which
            // Firebase/GCIP tokens do not include. It requires "exp" and
            // validates "iat" when present.
            new PermissiveValidAt(
                $this->clock,
                new \DateInterval('PT' . $parameters->clockSkewSeconds . 'S'),
            ),
        ];

        try {
            (new Validator())->assert($token, ...$constraints);
        } catch (RequiredConstraintsViolated $e) {
            throw new OidcTokenValidationException('Token validation failed', 0, $e);
        }

        // PermissiveValidAt already rejects a token without `exp`; this
        // guard narrows the claim's type and keeps the requirement local
        // to the storage write below. A token without `exp` would store
        // `jti_exp = NULL` in jwt_grant_history, and the replay-lookup
        // filter `jti_exp > ?` excludes NULL rows from the result set
        // (SQL: NULL > x is NULL, not true) — letting the same token be
        // replayed indefinitely. Reject up front so the storage layer
        // never sees a NULL exp from this path.
        $exp = $token->claims()->get('exp');
        if (!$exp instanceof \DateTimeImmutable) {
            throw new OidcTokenValidationException('Token missing required exp claim');
        }

        // Step 8: Verify iat is not unreasonably old
        $iat = $token->claims()->get('iat');
        if ($iat instanceof \DateTimeInterface) {
            $maxAge = $this->clock->now()->getTimestamp() - $parameters->maxTokenAgeSeconds;
            if ($iat->getTimestamp() < $maxAge) {
                throw new OidcTokenValidationException('Token iat claim is too far in the past');
            }
        }

        // Compute the per-token-issuance identifier once and use it for both
        // revocation and replay protection. computeReplayKey() returns the
        // literal `jti` claim when the IdP supplies one, or a synthetic
        // `oidc-synthetic:hash(iss|sub|iat)` value when it doesn't (notably
        // Firebase/GCIP in some configurations). Using the same key for both
        // checks means tokens without a jti are still revocable — the
        // operator revokes the synthetic key, and the validator rejects it
        // here.
        $replayKey = $this->computeReplayKey($token);
        $jti = $token->claims()->get('jti');

        // Step 9: Reject revoked tokens. Keyed on the replay key (not the raw
        // jti) so jti-less tokens are also revocation-checked.
        if ($this->revocationChecker->isRevoked($replayKey)) {
            throw new OidcTokenValidationException('Token has been revoked');
        }

        // JTI replay protection.
        //
        // Every ID-token validation records the replay key so a second
        // presentation of the same token is rejected.
        //
        // The repository's "jti_exp > ?" filter is passed the current clock
        // time (not the token's own exp), so the lookup returns "has this
        // key been seen recently, and is the stored record still within its
        // validity window". Records past their stored jti_exp naturally age
        // out.
        //
        // Keys are recorded and looked up under the issuer, so a SMART
        // client, which records its own JTIs under its server-assigned
        // client_id, cannot pre-record a predictable synthetic key and make
        // a user's next sign-in look like a replay.
        $issuerClaim = $token->claims()->get('iss');
        $issuerForRecord = is_string($issuerClaim) ? $issuerClaim : $parameters->expectedIssuer;
        $nowTimestamp = $this->clock->now()->getTimestamp();
        if ($this->jwtRepository->getClientJwtGrantHistory($issuerForRecord, $replayKey, $nowTimestamp) !== []) {
            throw new OidcTokenValidationException('ID token has already been used (replay detected)');
        }
        // exp is now guaranteed DateTimeImmutable by the explicit guard above.
        // saveJwtHistory uses INSERT IGNORE against the UNIQUE KEY on
        // jwt_grant_history (client_id, jti) and returns false when the unique
        // constraint blocked the row — i.e., a concurrent request slipped
        // past the SELECT above and inserted first. Treat that as the same
        // replay condition: fail closed.
        $inserted = $this->jwtRepository->saveJwtHistory(
            $replayKey,
            $issuerForRecord,
            $exp->getTimestamp(),
        );
        if (!$inserted) {
            throw new OidcTokenValidationException('ID token has already been used (replay detected)');
        }

        // Step 10: Map claims to NormalizedIdentity
        $claims = $this->extractClaims($token);

        if (!$this->claimMapper->supports($claims)) {
            throw new OidcTokenValidationException('Claim mapper does not support this token');
        }

        try {
            $identity = $this->claimMapper->map($claims);
        } catch (\RuntimeException $e) {
            throw new OidcTokenValidationException('Failed to map token claims to identity', 0, $e);
        }

        // Step 11: Build result. exp is guaranteed DateTimeImmutable by the
        // require-exp guard right after the PermissiveValidAt assertions above.
        // revocationKey is the validator's per-issuance identifier — equal
        // to the raw jti when the IdP supplied one, or a synthetic value
        // otherwise. Callers tracking the token across requests should
        // persist this, not the literal jti (which can be null).
        return new ValidatedToken(
            identity: $identity,
            claims: $claims,
            expiresAt: $exp,
            jti: is_string($jti) ? $jti : null,
            revocationKey: $replayKey,
        );
    }

    /**
     * Compute the replay-protection key for a token.
     *
     * Prefers the token's "jti" claim when present (the OIDC standard). Falls
     * back to a synthetic SHA-256 digest of (iss, sub, iat) when the provider
     * omits "jti" — this is stable per token issuance so a second presentation
     * of the same token still collides with the stored record.
     *
     * @throws OidcTokenValidationException When the token has neither jti nor
     *         the iss/sub/iat trio needed to compute a per-issuance synthetic
     *         key. Falling back to a constant placeholder would collide all
     *         tokens for the same (iss, sub) and let a single presented token
     *         lock the user out of subsequent logins.
     *
     * @return non-empty-string Either the literal `jti` (validated non-empty
     *         on the early return path) or `'oidc-synthetic:'` followed by a
     *         SHA-256 hex digest, which is always non-empty by construction.
     */
    private function computeReplayKey(Plain $token): string
    {
        $jti = $token->claims()->get('jti');
        if (is_string($jti) && $jti !== '') {
            return $jti;
        }

        $iat = $token->claims()->get('iat');
        $iatPart = match (true) {
            $iat instanceof \DateTimeInterface => (string) $iat->getTimestamp(),
            is_int($iat) => (string) $iat,
            default => null,
        };
        if ($iatPart === null) {
            throw new OidcTokenValidationException(
                'Token has neither jti nor iat; cannot compute replay key safely',
            );
        }

        $iss = $token->claims()->get('iss');
        $sub = $token->claims()->get('sub');
        if (!is_string($iss) || $iss === '' || !is_string($sub) || $sub === '') {
            throw new OidcTokenValidationException(
                'Token has no jti and missing iss or sub; cannot compute synthetic replay key',
            );
        }

        return 'oidc-synthetic:' . hash('sha256', $iss . '|' . $sub . '|' . $iatPart);
    }

    private function signerForAlgorithm(string $alg): Signer
    {
        return match ($alg) {
            'RS256' => new RsSha256(),
            'RS384' => new RsSha384(),
            'RS512' => new RsSha512(),
            default => throw new OidcTokenValidationException("No signer for algorithm: {$alg}"),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function extractClaims(Plain $token): array
    {
        $claims = [];
        foreach ($token->claims()->all() as $name => $value) {
            $claims[$name] = $value instanceof \DateTimeInterface ? $value->getTimestamp() : $value;
        }

        return $claims;
    }
}
