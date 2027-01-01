<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\OpenIDConnect;

use OpenEMR\Common\Auth\OpenIDConnect\ClientConnectionSettings;
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientConnectionSettingsTest extends TestCase
{
    /**
     * @return array<string, array{string, bool, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function browserUriProvider(): array
    {
        return [
            'empty' => ['', false, true],
            'HTTPS' => ['https://example.org/callback?app=1', true, true],
            'remote HTTP' => ['http://example.org/app', false, true],
            'localhost' => ['http://localhost:8080/app', true, true],
            'IPv4 loopback' => ['http://127.0.0.2/app', true, true],
            'IPv6 loopback' => ['http://[::1]:8080/app', true, true],
            'IPv6 address' => ['https://[2001:db8::1]/app', true, true],
            'malformed IPv6 address' => ['https://[:::1]/app', false, false],
            'unbracketed IPv6 address' => ['https://2001:db8::1/app', false, false],
            'forbidden host character' => ['https://exa<mple.org/app', false, false],
            'localhost subdomain' => ['http://localhost.example.org/app', false, true],
            'native app' => ['org.example.app:/callback', true, false],
            'custom scheme without a dot' => ['myapp://cb', false, false],
            'JavaScript scheme' => ['javascript:alert(1)', false, false],
            'unsupported scheme' => ['ftp://example.org/app', false, false],
            'relative path' => ['/callback', false, false],
            'missing host' => ['https:/callback', false, false],
            'invalid IPv6' => ['https://[:::1]/callback', false, false],
            'bracketed domain' => ['https://[example.org]/callback', false, false],
            'encoded hash in host' => ['https://exa%23mple.org/callback', false, false],
            'encoded slash in host' => ['https://exa%2Fmple.org/callback', false, false],
            'encoded backslash in HTTP host' => ['http://exa%5Cmple.org/app', false, false],
            'malformed host escape' => ['https://exa%mple.org/callback', false, false],
            'invalid UTF-8 in host' => ['https://exa%FFmple.org/callback', false, false],
            'valid escapes' => ['https://%65xample.org/a%2Fb?q=%23', true, true],
            'fragment' => ['https://example.org/app#part', false, false],
            'credentials' => ['https://user:pass@example.org/app', false, false],
            'space' => ['https://example.org/a b', false, false],
            'control character' => ["https://example.org/a\nb", false, false],
            'backslash' => ['https://example.org/a\\b', false, false],
        ];
    }

    #[DataProvider('browserUriProvider')]
    public function testBrowserUriRules(string $uri, bool $validRedirect, bool $validLaunch): void
    {
        $settings = new ClientConnectionSettings($uri, $uri, '', '');
        self::assertSame($validRedirect, $settings->hasValidRedirects());
        self::assertSame($validLaunch, $settings->hasValidLaunchUri());
    }

    public function testEveryRedirectMustBeValid(): void
    {
        $first = 'https://example.org/app|';
        self::assertTrue((new ClientConnectionSettings($first . 'org.example.app:/callback', '', '', ''))->hasValidRedirects());
        self::assertFalse((new ClientConnectionSettings($first . 'http://example.org/app', '', '', ''))->hasValidRedirects());
        self::assertFalse((new ClientConnectionSettings($first, '', '', ''))->hasValidRedirects());
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function jwksUriProvider(): array
    {
        // IP literals keep these checks independent of DNS.
        return [
            'optional' => ['', true],
            'public HTTPS' => ['https://1.1.1.1/keys', true],
            'public HTTP' => ['http://1.1.1.1/keys', false],
            'loopback' => ['https://127.0.0.1/keys', false],
            'private network' => ['https://10.0.0.1/keys', false],
            'credentials' => ['https://user@1.1.1.1/keys', false],
            'malformed' => ['https://', false],
        ];
    }

    #[DataProvider('jwksUriProvider')]
    public function testJwksUriRules(string $uri, bool $valid): void
    {
        self::assertSame($valid, (new ClientConnectionSettings('', '', $uri, ''))->hasValidJwksUri());
    }

    public function testReplacementNeedsAnRs384VerificationKey(): void
    {
        $rsa = ['kty' => 'RSA', 'n' => self::encodeBytes(256), 'e' => 'AQAB', 'kid' => 'signing'];
        $other = ['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => self::encodeBytes(32)];
        self::assertFalse(self::accepts($other));
        self::assertFalse(self::accepts(array_replace($rsa, ['n' => 'A'])));
        self::assertFalse(self::accepts(array_replace($rsa, ['n' => self::encodeBytes(128)])));
        self::assertFalse(self::accepts($rsa + ['alg' => 'RS256']));
        self::assertFalse(self::accepts($rsa + ['use' => 'enc']));
        self::assertFalse(self::accepts($rsa + ['key_ops' => ['sign']]));
        self::assertFalse(self::accepts($rsa, $other + ['d' => 'private']));
        self::assertTrue(self::accepts($rsa));
        self::assertTrue(self::accepts($other, $rsa + ['alg' => 'RS384', 'key_ops' => ['verify']]));
    }

    private static function encodeBytes(int $length): string
    {
        return rtrim(strtr(base64_encode(str_repeat("\xab", $length)), '+/', '-_'), '=');
    }

    /** @param array<string, string|list<string>> ...$keys */
    private static function accepts(array ...$keys): bool
    {
        $jwks = Json::encode(['keys' => $keys]);
        return (new ClientConnectionSettings('', '', '', $jwks))->hasValidJwks();
    }
}
