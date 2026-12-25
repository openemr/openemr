<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\OpenIDConnect\Logging;

use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\Token\Plain;
use Lcobucci\JWT\Token\Signature;
use OpenEMR\Common\Auth\OpenIDConnect\Logging\OAuthLogContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class OAuthLogContextTest extends TestCase
{
    public function testForSessionKeepsKeyNamesAndClientIdButNoSensitiveValues(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('client_id', 'client-abc');
        $session->set('csrf', 'super-secret-csrf-token');
        $session->set('csrf_private_key', 'csrf-private-key-bytes');
        $session->set('nonce', 'nonce-12345');
        $session->set('launch', 'opaque-launch-bearer-value');
        $session->set('redirect_uri', 'https://app.example/callback');
        $session->set('scopes', 'openid fhirUser launch/patient');
        $session->set('authRequestSerial', '{"outer":{"codeChallenge":"S256-PKCE-CHALLENGE"}}');
        $session->set('user_id', 'user-uuid-4242');
        $session->set('claims', ['email' => 'smith@hospital.test', 'name' => 'Dr. Smith']);

        $context = OAuthLogContext::forSession($session);

        self::assertSame('client-abc', $context['client_id']);
        self::assertSame(
            ['client_id', 'csrf', 'csrf_private_key', 'nonce', 'launch', 'redirect_uri', 'scopes', 'authRequestSerial', 'user_id', 'claims'],
            $context['session_keys'],
        );
        foreach (['csrf', 'nonce', 'launch', 'redirect_uri', 'scopes', 'authRequestSerial', 'user_id', 'claims'] as $key) {
            self::assertTrue($context['has_' . $key], $key);
        }

        $serialized = (new JoseEncoder())->jsonEncode($context);
        foreach (
            [
                'super-secret-csrf-token',
                'csrf-private-key-bytes',
                'nonce-12345',
                'opaque-launch-bearer-value',
                'app.example',
                'S256-PKCE-CHALLENGE',
                'user-uuid-4242',
                'smith@hospital.test',
                'Dr. Smith',
            ] as $secret
        ) {
            self::assertStringNotContainsString($secret, $serialized);
        }
    }

    public function testForSessionReportsEmptySlotsAsAbsent(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('csrf', '');
        $session->set('nonce', '0');
        $session->set('launch', null);
        $session->set('claims', []);

        $context = OAuthLogContext::forSession($session);

        self::assertNull($context['client_id']);
        self::assertFalse($context['has_csrf']);
        self::assertFalse($context['has_nonce']);
        self::assertFalse($context['has_launch']);
        self::assertFalse($context['has_claims']);
        self::assertFalse($context['has_user_id']);
    }

    public function testForAuthorizeQueryParamsKeepsPublicValuesAndFlagsTheRest(): void
    {
        $context = OAuthLogContext::forAuthorizeQueryParams([
            'client_id' => 'client-abc',
            'response_type' => 'code',
            'scope' => 'launch openid fhirUser patient/*.read',
            'state' => 'csrf-state-value',
            'nonce' => 'oidc-nonce-value',
            'code_challenge' => 'S256-pkce-challenge-value',
            'code_challenge_method' => 'S256',
            'launch' => 'opaque-launch-bearer',
            'redirect_uri' => 'https://app.example/cb',
            'aud' => 'https://server.example/fhir',
        ]);

        self::assertSame('client-abc', $context['client_id']);
        self::assertSame('code', $context['response_type']);
        self::assertSame('launch openid fhirUser patient/*.read', $context['scope']);
        self::assertSame('S256', $context['code_challenge_method']);
        self::assertSame(
            ['client_id', 'response_type', 'scope', 'state', 'nonce', 'code_challenge', 'code_challenge_method', 'launch', 'redirect_uri', 'aud'],
            $context['query_keys'],
        );
        self::assertTrue($context['has_state']);
        self::assertTrue($context['has_nonce']);
        self::assertTrue($context['has_code_challenge']);
        self::assertTrue($context['has_launch']);
        self::assertTrue($context['has_redirect_uri']);
        self::assertFalse($context['has_id_token_hint']);

        $serialized = (new JoseEncoder())->jsonEncode($context);
        foreach (['csrf-state-value', 'oidc-nonce-value', 'S256-pkce-challenge-value', 'opaque-launch-bearer', 'app.example', 'server.example'] as $secret) {
            self::assertStringNotContainsString($secret, $serialized);
        }
    }

    public function testForAuthorizeQueryParamsSanitizesAndCapsKeyNames(): void
    {
        $params = ["evil\nkey" => 'x'];
        for ($i = 0; $i < 100; $i++) {
            $params['p' . $i] = 'v';
        }

        $context = OAuthLogContext::forAuthorizeQueryParams($params);

        self::assertIsArray($context['query_keys']);
        self::assertCount(50, $context['query_keys']);
        self::assertSame('evil_key', $context['query_keys'][0]);
        self::assertNull($context['client_id']);
    }

    public function testForJwtAssertionKeepsIdentifiersAndKeyNamesButNoClaimValues(): void
    {
        $token = $this->buildToken(
            ['alg' => 'RS384', 'kid' => 'fixture-kid', 'typ' => 'JWT'],
            [
                'iss' => 'attacker-supplied-issuer',
                'sub' => 'attacker-supplied-subject',
                'jti' => 'fixture-jti-uuid',
                'exp' => 1234567890,
            ],
        );

        $context = OAuthLogContext::forJwtAssertion($token, 'real-client-id');

        self::assertSame(
            [
                'client_id' => 'real-client-id',
                'kid' => 'fixture-kid',
                'alg' => 'RS384',
                'jti' => 'fixture-jti-uuid',
                'claim_keys' => ['iss', 'sub', 'jti', 'exp'],
                'header_keys' => ['alg', 'kid', 'typ'],
            ],
            $context,
        );
    }

    public function testForJwtAssertionReplacesUnsafeBytes(): void
    {
        $token = $this->buildToken(
            ['kid' => "good-kid\n[INJECTED] rogue line\rERROR", 'alg' => ['not', 'a', 'string']],
            ['jti' => "jti\twith\ttabs"],
        );

        $context = OAuthLogContext::forJwtAssertion($token, 'client');

        self::assertSame('good-kid__INJECTED__rogue_line_ERROR', $context['kid']);
        self::assertSame('', $context['alg']);
        self::assertSame('jti_with_tabs', $context['jti']);
    }

    public function testForJwtAssertionCapsScalarLengthAndKeyCount(): void
    {
        $claims = ['jti' => str_repeat('b', 5000)];
        for ($i = 0; $i < 200; $i++) {
            $claims['claim_' . $i] = $i;
        }
        $token = $this->buildToken(['kid' => str_repeat('a', 5000)], $claims);

        $context = OAuthLogContext::forJwtAssertion($token, 'client');

        self::assertSame(str_repeat('a', 64), $context['kid']);
        self::assertSame(str_repeat('b', 64), $context['jti']);
        self::assertCount(50, $context['claim_keys']);
    }

    /**
     * Builds the token from data sets directly so tests can supply values a JOSE encoder would refuse.
     *
     * @param array<non-empty-string, mixed> $headers
     * @param array<non-empty-string, mixed> $claims
     */
    private function buildToken(array $headers, array $claims): Plain
    {
        return new Plain(
            new DataSet($headers, 'encoded-headers'),
            new DataSet($claims, 'encoded-claims'),
            new Signature('signature-hash', 'encoded-signature'),
        );
    }
}
