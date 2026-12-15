<?php

/**
 * Authorization Server Member
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2020 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Auth\OpenIDConnect\Entities;

use DateTimeImmutable;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\Traits\AccessTokenTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;
use OpenEMR\Common\Auth\OpenIDConnect\ServerSigningKeyId;
use Webmozart\Assert\Assert;

class AccessTokenEntity implements AccessTokenEntityInterface
{
    use AccessTokenTrait;
    use TokenEntityTrait;
    use EntityTrait;

    /**
     * @var bool
     */
    private bool $revoked = false;

    /** @var ?non-empty-string */
    private ?string $issuer = null;

    /** @param ?non-empty-string $issuer */
    public function setIssuer(?string $issuer): void
    {
        $this->issuer = $issuer;
    }
    /** @return ?non-empty-string */
    public function getIssuer(): ?string
    {
        return $this->issuer;
    }

    public function setIsRevoked(bool $revoked): void
    {
        $this->revoked = $revoked;
    }

    public function isRevoked(): bool
    {
        return $this->revoked;
    }

    public function isExpired(): bool
    {
        return $this->getExpiryDateTime() < new DateTimeImmutable();
    }

    // Note iss wasn't required in OAuth2 league https://github.com/thephpleague/oauth2-server/issues/1434
    // but it now is a required part of OAuth2 JWT access tokens. So we override the method to add it.
    // it appears that this may come in the future https://github.com/thephpleague/oauth2-server/issues/1434
    private function convertToJWT()
    {
        $this->initJwtConfiguration();

        // lcobucci/jwt 5 types these claims as non-empty strings; refuse to sign a token without them.
        $clientId = $this->getClient()->getIdentifier();
        Assert::stringNotEmpty($clientId, 'Access token client identifier must be a non-empty string');
        $tokenId = $this->getIdentifier();
        Assert::stringNotEmpty($tokenId, 'Access token identifier must be a non-empty string');
        $userIdentifier = $this->getUserIdentifier();
        if (is_int($userIdentifier)) {
            $userIdentifier = (string) $userIdentifier;
        }
        Assert::stringNotEmpty($userIdentifier, 'Access token user identifier must be set');

        $builder = $this->jwtConfiguration->builder()
            ->permittedFor($clientId)
            ->identifiedBy($tokenId)
            ->issuedAt(new DateTimeImmutable())
            ->canOnlyBeUsedAfter(new DateTimeImmutable())
            ->expiresAt($this->getExpiryDateTime())
            ->relatedTo($userIdentifier)
            ->withClaim('scopes', $this->getScopes());
        // add issuer to token
        $issuer = $this->getIssuer();
        if ($issuer !== null) {
            $builder = $builder->issuedBy($issuer);
        }

        $keyId = ServerSigningKeyId::fromPrivateKeyContents(
            $this->privateKey->getKeyContents(),
            $this->privateKey->getPassPhrase() ?? ''
        );

        return $builder
            ->withHeader('kid', $keyId)
            ->getToken($this->jwtConfiguration->signer(), $this->jwtConfiguration->signingKey());
    }
}
