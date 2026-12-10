<?php

/**
 * JsonWebKeyParser.php
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect\JWT;

use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use League\OAuth2\Server\CryptTrait;
use Psr\Clock\ClockInterface;
use Webmozart\Assert\Assert;

class JsonWebKeyParser
{
    use CryptTrait;

    /**
     * @param non-empty-string $publicKeyLocation
     */
    public function __construct(
        string $oaEncryptionKey,
        private string $publicKeyLocation,
        private readonly ClockInterface $clock,
    ) {
        $this->setEncryptionKey($oaEncryptionKey);
    }

    public function parseRefreshToken($rawToken): array
    {
        if (!is_string($rawToken) || $rawToken === '') {
            throw new \InvalidArgumentException("Token cannot be empty");
        }
        $refreshTokenData = null;
        $refreshToken = $this->decrypt($rawToken);
        $refreshTokenData = \json_decode($refreshToken, true);
        $result = [
            'active' => true,
            'status' => 'active',
            'scope' => $refreshTokenData['scopes'],
            'exp' => $refreshTokenData['expire_time'],
            'sub' => $refreshTokenData['user_id'],
            'jti' => $refreshTokenData['refresh_token_id'],
            'client_id' => $refreshTokenData['client_id'] ?? '' // should always be there since we use it in the renewal
        ];
        if ($refreshTokenData['expire_time'] < $this->clock->now()->getTimestamp()) {
            $result['active'] = false;
            $result['status'] = 'expired';
        }
        return $result;
    }

    public function parseAccessToken($rawToken): array
    {
        if (!is_string($rawToken) || $rawToken === '') {
            throw new \InvalidArgumentException("Token cannot be empty");
        }

        // Parse the JWT here; SignedWith below checks its signature.
        $token = (new Parser(new JoseEncoder()))->parse($rawToken);
        Assert::isInstanceOf($token, UnencryptedToken::class, 'Token must be an unencrypted JWT');
        // defaults
        $result = [
            'active' => true,
            'status' => 'active',
            'scope' => implode(" ", $token->claims()->get('scopes')),
            'exp' => $token->claims()->get('exp'),
            'sub' => $token->claims()->get('sub'), // user_id
            'jti' => $token->claims()->get('jti'),
            'aud' => $token->claims()->get('aud'),
            'iss' => $token->claims()->get('iss'),
        ];

        // Attempt to validate the JWT
        $validator = new Validator();
        try {
            if ($validator->validate($token, (new SignedWith(new Sha256(), InMemory::file($this->publicKeyLocation)))) === false) {
                $result['active'] = false;
                $result['status'] = 'failed_verification';
            }
        } catch (\Throwable) {
            $result['active'] = false;
            $result['status'] = 'invalid_signature';
        }

        // Ensure access token hasn't expired
        if ($token->isExpired($this->clock->now()) === true) {
            $result['active'] = false;
            $result['status'] = 'expired';
        }

        return $result;
    }

    public function getTokenHintFromToken($rawToken): string
    {
        if (!is_string($rawToken) || $rawToken === '') {
            throw new \InvalidArgumentException("Token cannot be empty");
        }
        // determine if access or refresh.
        $access_parts = explode('.', $rawToken);
        $token_hint = count($access_parts) === 3 ? 'access_token' : 'refresh_token';
        return $token_hint;
    }
}
