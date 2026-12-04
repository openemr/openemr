<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect;

use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Http\SsrfSafeUrlValidator;

final readonly class ClientConnectionSettings
{
    public function __construct(
        public string $redirectUri,
        public string $launchUri,
        public string $jwksUri,
        public string $jwks,
    ) {
    }

    public static function fromClient(ClientEntity $client): self
    {
        $redirect = $client->getRedirectUri();
        return new self(
            is_array($redirect) ? implode('|', $redirect) : $redirect,
            $client->getLaunchUri(),
            $client->getJwksUri() ?? '',
            $client->getJwks() ?? '',
        );
    }

    public function version(): string
    {
        return hash('sha256', serialize($this));
    }

    public function hasKeys(): bool
    {
        return $this->jwksUri !== '' || $this->jwks !== '';
    }

    public function hasValidRedirects(): bool
    {
        foreach (explode('|', $this->redirectUri) as $uri) {
            if (!self::isValidBrowserUri($uri, allowNativeScheme: true)) {
                return false;
            }
        }
        return true;
    }

    public function hasValidLaunchUri(): bool
    {
        return $this->launchUri === '' || self::isValidBrowserUri($this->launchUri);
    }

    private static function isValidBrowserUri(string $uri, bool $allowNativeScheme = false): bool
    {
        if (preg_match('/[\x00-\x20\x7f]/', $uri) !== 0 || str_contains($uri, chr(92))) {
            return false;
        }
        $parts = parse_url($uri);
        if ($parts === false || !isset($parts['scheme']) || isset($parts['fragment']) || isset($parts['user'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        return in_array($scheme, ['http', 'https'], true)
            ? ($parts['host'] ?? '') !== ''
            : $allowNativeScheme && str_contains($scheme, '.');
    }

    public function hasValidJwksUri(): bool
    {
        return $this->jwksUri === '' || (new SsrfSafeUrlValidator(['https']))->validate($this->jwksUri) === null;
    }

    public function hasValidJwks(): bool
    {
        if ($this->jwks === '') {
            return true;
        }
        $set = json_decode($this->jwks);
        if (!$set instanceof \stdClass || !is_array($set->keys ?? null) || $set->keys === []) {
            return false;
        }
        foreach ($set->keys as $key) {
            if (!$key instanceof \stdClass || !is_string($key->kty ?? null) || $key->kty === '') {
                return false;
            }
            // A registered set is published key material for signature verification.
            if ($key->kty === 'oct' || property_exists($key, 'd') || property_exists($key, 'k')) {
                return false;
            }
        }
        return true;
    }
}
