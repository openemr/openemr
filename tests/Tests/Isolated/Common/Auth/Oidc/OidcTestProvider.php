<?php

/**
 * A fake OIDC identity provider for tests: signs ID tokens and serves its
 * discovery document and JWKS through a PSR-18 client.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\Oidc;

use GuzzleHttp\Psr7\Response;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Tests\Support\Crypto\RsaTestKeyPair;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class OidcTestProvider implements ClientInterface
{
    public const ISSUER = 'https://idp.example';
    public const AUDIENCE = 'openemr-client';
    public const JWKS_URI = 'https://idp.example/keys';
    public const KID = 'key-1';
    public const SUBJECT = 'user-at-idp';

    private static ?RsaTestKeyPair $keyPair = null;

    /** @var list<string> */
    public array $requestedUrls = [];

    /** @var array<string, array{int, string}> status and body per URL */
    private array $responses;

    public function __construct()
    {
        $this->responses = [
            self::ISSUER . '/.well-known/openid-configuration' => [200, Json::encode([
                'issuer' => self::ISSUER,
                'jwks_uri' => self::JWKS_URI,
            ])],
            self::JWKS_URI => [200, Json::encode(['keys' => [self::jwk(self::KID)]])],
        ];
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $url = (string) $request->getUri();
        $this->requestedUrls[] = $url;

        [$status, $body] = $this->responses[$url] ?? [404, ''];

        return new Response($status, [], $body);
    }

    public function respond(string $url, int $status, string $body = ''): void
    {
        $this->responses[$url] = [$status, $body];
    }

    /**
     * Signs an ID token. Claims and headers set to null are left out.
     *
     * @param array<string, mixed> $claims merged over iss, aud, sub, jti, iat and exp
     * @param array<string, mixed> $headers merged over alg and kid
     */
    public static function idToken(\DateTimeImmutable $now, array $claims = [], array $headers = []): string
    {
        $claims = array_filter(array_merge([
            'iss' => self::ISSUER,
            'aud' => self::AUDIENCE,
            'sub' => self::SUBJECT,
            'jti' => 'jti-' . bin2hex(random_bytes(8)),
            'iat' => $now->getTimestamp(),
            'exp' => $now->getTimestamp() + 3600,
        ], $claims), static fn(mixed $value): bool => $value !== null);
        $headers = array_filter(
            array_merge(['typ' => 'JWT', 'alg' => 'RS256', 'kid' => self::KID], $headers),
            static fn(mixed $value): bool => $value !== null,
        );

        $payload = self::base64Url(Json::encode($headers)) . '.' . self::base64Url(Json::encode($claims));
        $signature = (new Sha256())->sign($payload, InMemory::plainText(self::keyPair()->privateKeyPem));

        return $payload . '.' . self::base64Url($signature);
    }

    /**
     * @return array<string, string>
     */
    public static function jwk(string $kid): array
    {
        return [
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => $kid,
            'n' => self::keyPair()->modulus,
            'e' => self::keyPair()->exponent,
        ];
    }

    private static function keyPair(): RsaTestKeyPair
    {
        return self::$keyPair ??= RsaTestKeyPair::generate();
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
