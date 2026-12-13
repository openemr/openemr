<?php

/**
 * Serves the OAuth2 server's public JSON Web Key Set
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2025 Stephen Nielson <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\RestControllers\Authorization;

use League\OAuth2\Server\Exception\OAuthServerException;
use OpenEMR\Common\Auth\OpenIDConnect\ServerSigningKeyId;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Utils\HttpUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class OAuth2PublicJsonWebKeyController
{
    public function __construct(private readonly string $publicKeyPath)
    {
        // Constructor can be used for dependency injection if needed
    }

    /**
     * @return Response
     * @throws OAuthServerException
     */
    public function getJsonWebKeyResponse(HttpRestRequest $request): Response
    {
        $public = file_get_contents($this->publicKeyPath);
        if ($public === false) {
            throw OAuthServerException::serverError("Failed to read public key file");
        }
        $publicKey = openssl_pkey_get_public($public);
        if ($publicKey === false) {
            throw OAuthServerException::serverError("Failed to parse public key");
        }
        $keyPublic = openssl_pkey_get_details($publicKey);
        if ($keyPublic === false || !isset($keyPublic['rsa']['n'], $keyPublic['rsa']['e'])) {
            throw OAuthServerException::serverError("Failed to parse public key");
        }
        $modulus = $keyPublic['rsa']['n'];
        $exponent = $keyPublic['rsa']['e'];
        if (!is_string($modulus) || !is_string($exponent)) {
            throw OAuthServerException::serverError("Failed to parse public key");
        }
        $key_info = [
            'kty' => 'RSA',
            'n' => HttpUtils::base64url_encode($modulus),
            'e' => HttpUtils::base64url_encode($exponent),
            'kid' => ServerSigningKeyId::fromRsaParameters($modulus, $exponent),
        ];
        $key_info['use'] = 'sig';

        $jsonData = ['keys' => [$key_info]];

        $request->getSession()->invalidate();
        return new JsonResponse($jsonData);
    }
}
