<?php

/**
 * Generates the OpenID Connect id_token for OpenEMR's SMART on FHIR / OAuth2
 * token responses.
 *
 * The id_token issuance logic is ported from
 * steverhoades/oauth2-openid-connect-server v3.0.1 (MIT License),
 * originally authored by Steve Rhoades. Full MIT permission notice preserved
 * at src/Common/Auth/OpenIDConnect/LICENSE.steverhoades-oauth2-openid-connect-server.
 *
 * @package   OpenEMR
 * @link      http://hl7.org/fhir/smart-app-launch/scopes-and-launch-context/index.html
 * @link      https://www.open-emr.org
 * @link      https://github.com/steverhoades/oauth2-openid-connect-server
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Steve Rhoades <sedonami@gmail.com>
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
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
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\IdentityProviderInterface;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\OEGlobalsBag;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

class OEIdTokenResponse extends BearerTokenResponse
{
    public const SCOPE_SMART_LAUNCH = 'launch';
    public const SCOPE_OFFLINE_ACCESS = 'offline_access';
    public const SCOPE_SMART_LAUNCH_PATIENT = 'launch/patient';

    /**
     * Context values used when issuing new tokens. Populated by the refresh
     * grant path so a new access token can preserve existing context.
     *
     * @var array<array-key, mixed>|null
     */
    private ?array $contextForNewTokens = null;

    private readonly ClockInterface $clock;

    public function __construct(
        private readonly OEGlobalsBag                    $globalsBag,
        private readonly SessionInterface                $session,
        private readonly IdentityProviderInterface       $identityProvider,
        private readonly ClaimExtractor                  $claimExtractor,
        private readonly SMARTSessionTokenContextBuilder $contextBuilder,
        private readonly LoggerInterface                 $logger = new NullLogger(),
        ?ClockInterface                                  $clock = null,
    ) {
        $this->clock = $clock ?? ServiceContainer::getClock();
    }

    /**
     * {@inheritdoc}
     */
    public function generateHttpResponse(ResponseInterface $response): ResponseInterface
    {
        // If the authorized scopes include offline_access we let the League
        // bearer-token response emit as usual (access + refresh tokens).
        // offline_access should only be granted to confidential clients (that
        // can keep a secret) so we don't need to check the client type here.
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

        // The SMART spec requires the authorized scopes to be returned on
        // the token response. They're already inside the access token, but
        // to stay spec-compliant we echo them at the envelope level too.
        $extraParams['scope'] = $this->getScopeString($accessToken->getScopes());

        $this->logger->debug('OEIdTokenResponse->getExtraParams() built extra params', [
            'keys' => array_keys($extraParams),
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

        $builder = $this->getBuilder($accessToken, $userEntity);

        $claims = $this->claimExtractor->extract($accessToken->getScopes(), $userEntity->getClaims());
        foreach ($claims as $claimName => $claimValue) {
            if (!is_string($claimName) || $claimName === '') {
                continue;
            }
            $builder = $builder->withClaim($claimName, $claimValue);
        }

        $keyContents = $this->privateKey->getKeyContents();
        if ($keyContents === '') {
            $keyContents = (new Filesystem())->readFile($this->privateKey->getKeyPath());
        }
        if ($keyContents === '') {
            throw new RuntimeException('Unable to read private signing key for id_token issuance');
        }

        $token = $builder->getToken(
            new Sha256(),
            InMemory::plainText($keyContents, (string) $this->privateKey->getPassPhrase()),
        );

        return ['id_token' => $token->toString()];
    }

    protected function getBuilder(AccessTokenEntityInterface $accessToken, UserEntityInterface $userEntity): Builder
    {
        $builder = TokenBuilder::new(new JoseEncoder(), ChainedFormatter::withUnixTimestampDates());

        $clientId = $accessToken->getClient()->getIdentifier();
        if ($clientId === '') {
            throw new RuntimeException('Access token client has no identifier for id_token issuance');
        }
        $siteAddr = $this->globalsBag->getString('site_addr_oath');
        $siteId = $this->session->get('site_id');
        $issuer = $siteAddr
            . $this->globalsBag->getKernel()->getWebRoot()
            . '/oauth2/'
            . (is_string($siteId) ? $siteId : '');
        $userId = $userEntity->getIdentifier();
        if (!is_string($userId) || $userId === '') {
            throw new RuntimeException('User entity has no identifier for id_token issuance');
        }

        $builder = $builder
            ->permittedFor($clientId)
            ->issuedBy($issuer)
            ->issuedAt(new \DateTimeImmutable('@' . $this->clock->now()->getTimestamp()))
            ->expiresAt(new \DateTimeImmutable('@' . $accessToken->getExpiryDateTime()->getTimestamp()))
            ->relatedTo($userId);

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
            $scopeId = (string) $scope->getIdentifier();
            // Don't include granular api:<resource> scopes in the envelope
            // scope string. They're still bundled into the access token but
            // exposing them here breaks ONC certification, which rejects
            // custom scope permissions even though they're valid per spec.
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
     * Returns the context to use for new access tokens: the existing context
     * if one was preserved (refresh grant), otherwise a fresh context derived
     * from the scopes.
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
