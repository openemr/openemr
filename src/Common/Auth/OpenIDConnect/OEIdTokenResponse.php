<?php

/**
 * Generates the OpenID Connect id_token for OpenEMR's SMART on FHIR / OAuth2
 * token responses.
 *
 * Steve Rhoades wrote the id_token issuance logic this file ports, in
 * steverhoades/oauth2-openid-connect-server v3.0.1 (MIT License). Its full
 * MIT permission notice is in
 * src/Common/Auth/OpenIDConnect/LICENSE.steverhoades-oauth2-openid-connect-server.
 *
 * @package   OpenEMR
 * @link      http://hl7.org/fhir/smart-app-launch/scopes-and-launch-context/index.html
 * @link      https://www.open-emr.org
 * @link      https://github.com/steverhoades/oauth2-openid-connect-server
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Steve Rhoades <sedonami@gmail.com>
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2020 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2018 Steve Rhoades <sedonami@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect;

use Lcobucci\JWT\Builder;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Builder as TokenBuilder;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;
use Nyholm\Psr7\Stream;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\IdentityProviderInterface;
use OpenEMR\Common\Utils\Json;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Webmozart\Assert\Assert;

class OEIdTokenResponse extends BearerTokenResponse
{
    public const SCOPE_SMART_LAUNCH = 'launch';
    public const SCOPE_OFFLINE_ACCESS = 'offline_access';
    public const SCOPE_SMART_LAUNCH_PATIENT = 'launch/patient';

    /**
     * Context values for new tokens. The refresh grant sets these so a new
     * access token keeps the existing context.
     *
     * @var array<array-key, mixed>|null
     */
    private ?array $contextForNewTokens = null;

    /**
     * @param non-empty-string $issuer The "iss" claim, the same URL AuthorizationController checks id_token_hint against
     */
    public function __construct(
        private readonly string                          $issuer,
        private readonly SessionInterface                $session,
        private readonly IdentityProviderInterface       $identityProvider,
        private readonly ClaimExtractor                  $claimExtractor,
        private readonly SMARTSessionTokenContextBuilder $contextBuilder,
        private readonly LoggerInterface                 $logger,
        private readonly ClockInterface                  $clock,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function generateHttpResponse(ResponseInterface $response): ResponseInterface
    {
        // If the authorized scopes include offline_access we let the League
        // bearer-token response emit as usual (access + refresh tokens).
        // Only confidential clients (which can keep a secret) receive
        // offline_access, so this skips checking the client type.
        // @see https://github.com/thephpleague/oauth2-server/issues/1005 for
        // why the League server doesn't handle offline_access itself.
        if ($this->hasScope($this->accessToken->getScopes(), self::SCOPE_OFFLINE_ACCESS)) {
            $this->logger->debug(
                'OEIdTokenResponse->generateHttpResponse() offline_access scope present, deferring to parent',
            );
            return parent::generateHttpResponse($response);
        }

        $expireDateTime = $this->accessToken->getExpiryDateTime()->getTimestamp();

        $responseParams = [
            'token_type'   => 'Bearer',
            'expires_in'   => $expireDateTime - $this->clock->now()->getTimestamp(),
            'access_token' => (string) $this->accessToken,
        ];

        $responseBody = Json::encode(array_merge($this->getExtraParams($this->accessToken), $responseParams));

        return $response
            ->withStatus(Response::HTTP_OK)
            ->withHeader('pragma', 'no-cache')
            ->withHeader('cache-control', 'no-store')
            ->withHeader('content-type', 'application/json; charset=UTF-8')
            ->withBody(Stream::create($responseBody));
    }

    /**
     * Emits the id_token alongside OpenEMR's SMART context parameters.
     *
     * @return array<array-key, mixed>
     */
    protected function getExtraParams(AccessTokenEntityInterface $accessToken): array
    {
        $idTokenParams = $this->buildIdTokenParams($accessToken);

        $contextParams = $this->getContextForNewAccessTokens($accessToken->getScopes());

        $extraParams = array_merge($idTokenParams, $contextParams);

        // The SMART spec requires the token response to carry the authorized
        // scopes. The access token already holds them, but to stay
        // spec-compliant we echo them at the envelope level too.
        $extraParams['scope'] = $this->getScopeString($accessToken->getScopes());

        $this->logger->debug('OEIdTokenResponse->getExtraParams() final params', [
            'param_keys' => array_keys($extraParams),
            'has_id_token' => array_key_exists('id_token', $extraParams),
        ]);

        return $extraParams;
    }

    /**
     * Builds and signs the id_token JWT. Returns an empty array when the
     * access token's scopes do not include `openid`.
     *
     * Ported from steverhoades/oauth2-openid-connect-server v3.0.1
     * IdTokenResponse::getExtraParams().
     *
     * @return array<string, string>
     */
    private function buildIdTokenParams(AccessTokenEntityInterface $accessToken): array
    {
        if (!$this->hasScope($accessToken->getScopes(), 'openid')) {
            return [];
        }

        $userIdentifier = $accessToken->getUserIdentifier();
        if (!is_string($userIdentifier) || $userIdentifier === '') {
            throw new RuntimeException('Access token is missing a user identifier for id_token issuance');
        }

        $userEntity = $this->identityProvider->getUserEntityByIdentifier($userIdentifier);

        // CryptKey loads the key contents at construction, so there is no file to fall back to.
        $keyContents = $this->privateKey->getKeyContents();
        if ($keyContents === '') {
            throw new RuntimeException('Private signing key has no contents for id_token issuance');
        }

        $builder = $this->getBuilder($accessToken, $userEntity);

        $claims = $this->claimExtractor->extract($accessToken->getScopes(), $userEntity->getClaims());
        foreach ($claims as $claimName => $claimValue) {
            if (!is_string($claimName) || $claimName === '') {
                continue;
            }
            $builder = $builder->withClaim($claimName, $claimValue);
        }

        $token = $builder->getToken(
            new Sha256(),
            InMemory::plainText($keyContents, $this->privateKey->getPassPhrase() ?? ''),
        );

        return ['id_token' => $token->toString()];
    }

    protected function getBuilder(AccessTokenEntityInterface $accessToken, UserEntityInterface $userEntity): Builder
    {
        $builder = TokenBuilder::new(new JoseEncoder(), ChainedFormatter::withUnixTimestampDates());
        $keyId = ServerSigningKeyId::fromPrivateKeyContents(
            $this->privateKey->getKeyContents(),
            $this->privateKey->getPassPhrase() ?? ''
        );

        // lcobucci/jwt 5 types these claims as non-empty strings; refuse to sign a token without them.
        $audience = $accessToken->getClient()->getIdentifier();
        Assert::stringNotEmpty($audience, 'ID token audience (client identifier) must be a non-empty string');
        $subject = $userEntity->getIdentifier();
        Assert::stringNotEmpty($subject, 'ID token subject (user identifier) must be a non-empty string');

        $builder = $builder
            ->withHeader('kid', $keyId)
            ->permittedFor($audience)
            ->issuedBy($this->issuer)
            ->issuedAt(new \DateTimeImmutable('@' . $this->clock->now()->getTimestamp()))
            ->expiresAt(new \DateTimeImmutable('@' . $accessToken->getExpiryDateTime()->getTimestamp()))
            ->relatedTo($subject);

        if ($this->session->has('nonce')) {
            $this->logger->debug('OEIdTokenResponse->getBuilder() nonce found in session');
            $builder = $builder->withClaim('nonce', $this->session->get('nonce'));
        } else {
            $this->logger->debug('OEIdTokenResponse->getBuilder() no nonce found in session');
        }

        return $builder;
    }

    /**
     * @param array<ScopeEntityInterface> $scopes
     */
    private function hasScope(array $scopes, string $searchScope): bool
    {
        foreach ($scopes as $scope) {
            if ($scope->getIdentifier() === $searchScope) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<ScopeEntityInterface> $scopes
     */
    private function getScopeString(array $scopes): string
    {
        $scopeList = [];
        foreach ($scopes as $scope) {
            $scopeId = $scope->getIdentifier();
            // Leave granular api:<resource> scopes out of the envelope scope
            // string. The access token still carries them, but listing them
            // here breaks ONC certification, which rejects custom scope
            // permissions even though they're valid per spec.
            if (!str_starts_with($scopeId, 'api:')) {
                $scopeList[] = $scopeId;
            }
        }
        return implode(' ', $scopeList);
    }

    /**
     * Sets the context array saved to the database for new access tokens.
     *
     * @param array<array-key, mixed> $context
     */
    public function setContextForNewTokens(array $context): void
    {
        $this->contextForNewTokens = $context !== [] ? $context : null;
    }

    /**
     * Returns the context for new access tokens: the context the refresh
     * grant kept, when there is one, otherwise a fresh context built from
     * the scopes.
     *
     * @param array<ScopeEntityInterface> $scopes
     * @return array<array-key, mixed>
     */
    private function getContextForNewAccessTokens(array $scopes): array
    {
        if ($this->contextForNewTokens !== null && $this->contextForNewTokens !== []) {
            return $this->contextBuilder->getContextForScopesWithExistingContext($this->contextForNewTokens, $scopes);
        }

        return $this->contextBuilder->getContextForScopes($scopes);
    }
}
