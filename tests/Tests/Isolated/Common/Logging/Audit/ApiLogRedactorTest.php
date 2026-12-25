<?php

/**
 * Tests for ApiLogRedactor
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging\Audit;

use OpenEMR\Common\Logging\Audit\ApiLogRedactor;
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApiLogRedactorTest extends TestCase
{
    private ApiLogRedactor $redactor;

    protected function setUp(): void
    {
        $this->redactor = new ApiLogRedactor();
    }

    public function testTokenRequestFormEncodedPasswordRedacted(): void
    {
        $body = 'grant_type=password&username=admin&password=hunter2&scope=user%2FPatient.read';
        $redacted = $this->redactor->redactRequest('/oauth2/default/token', $body);
        parse_str($redacted, $parsed);
        self::assertSame(ApiLogRedactor::SENTINEL, $parsed['password'] ?? null);
        self::assertSame('admin', $parsed['username']);
        self::assertSame('password', $parsed['grant_type']);
        self::assertSame('user/Patient.read', $parsed['scope']);
    }

    public function testTokenRequestFormEncodedClientSecretAndCodeVerifierRedacted(): void
    {
        $body = 'grant_type=authorization_code&code=abc&client_id=cid&client_secret=supersecret&code_verifier=xyz';
        $redacted = $this->redactor->redactRequest('/oauth2/default/token', $body);
        parse_str($redacted, $parsed);
        self::assertSame(ApiLogRedactor::SENTINEL, $parsed['client_secret']);
        self::assertSame(ApiLogRedactor::SENTINEL, $parsed['code_verifier']);
        self::assertSame(ApiLogRedactor::SENTINEL, $parsed['code']);
        self::assertSame('cid', $parsed['client_id']);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function tokenRequestCredentialFieldProvider(): iterable
    {
        foreach (['client_assertion', 'client_secret', 'code', 'code_verifier', 'device_code', 'password', 'refresh_token'] as $field) {
            yield $field => [$field];
        }
    }

    #[DataProvider('tokenRequestCredentialFieldProvider')]
    public function testTokenRequestCredentialFieldRedacted(string $field): void
    {
        $body = http_build_query(['grant_type' => 'refresh_token', 'client_id' => 'cid', $field => 'secret-value']);
        $redacted = $this->redactor->redactRequest('/oauth2/default/token', $body);
        parse_str($redacted, $parsed);
        self::assertSame(ApiLogRedactor::SENTINEL, $parsed[$field] ?? null);
        self::assertSame('refresh_token', $parsed['grant_type'] ?? null);
        self::assertSame('cid', $parsed['client_id'] ?? null);
        self::assertStringNotContainsString('secret-value', $redacted);
    }

    public function testMalformedJsonTokenRequestIsReplacedWhole(): void
    {
        $body = '{"grant_type":"password","password":"hunter2",';
        self::assertSame(ApiLogRedactor::SENTINEL, $this->redactor->redactRequest('/oauth2/default/token', $body));
    }

    public function testMalformedJsonRegistrationRequestIsReplacedWhole(): void
    {
        $body = '  [{"client_secret":"s"}';
        self::assertSame(ApiLogRedactor::SENTINEL, $this->redactor->redactRequest('/oauth2/default/registration', $body));
    }

    /**
     * @return iterable<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function otherOAuth2RequestProvider(): iterable
    {
        yield 'login' => ['/oauth2/default/provider/login', 'username=admin&password=hunter2&csrf_token_form=x'];
        yield 'login with mfa' => ['/oauth2/default/provider/login', 'username=admin&password=hunter2&mfa_token=123456'];
        yield 'introspect' => ['/oauth2/default/introspect', 'token=rt-abc&client_id=cid&client_secret=s'];
        yield 'logout' => ['/oauth2/default/logout?id_token_hint=x', 'id_token_hint=eyJ'];
        yield 'json body' => ['/oauth2/default/introspect', '{"token":"rt-abc"}'];
    }

    #[DataProvider('otherOAuth2RequestProvider')]
    public function testOtherOAuth2RequestBodiesAreReplacedWhole(string $url, string $body): void
    {
        self::assertSame(ApiLogRedactor::SENTINEL, $this->redactor->redactRequest($url, $body));
    }

    public function testOtherOAuth2ResponseBodiesPassThrough(): void
    {
        $body = Json::encode(['active' => true, 'scope' => 'openid']);
        self::assertSame($body, $this->redactor->redactResponse('/oauth2/default/introspect', $body));
    }

    public function testTokenRequestJsonBodyAlsoRedacted(): void
    {
        $body = json_encode(['grant_type' => 'password', 'username' => 'admin', 'password' => 'hunter2']);
        self::assertIsString($body);
        $redacted = $this->redactor->redactRequest('/oauth2/default/token', $body);
        $decoded = json_decode($redacted, true);
        self::assertIsArray($decoded);
        self::assertSame(ApiLogRedactor::SENTINEL, $decoded['password']);
        self::assertSame('admin', $decoded['username']);
    }

    public function testTokenResponseRedactsBearerFields(): void
    {
        $body = json_encode([
            'access_token' => 'eyJhbGciOi...',
            'refresh_token' => 'rt-abc',
            'id_token' => 'id-abc',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'scope' => 'user/Patient.read',
        ]);
        self::assertIsString($body);
        $redacted = $this->redactor->redactResponse('/oauth2/default/token', $body);
        $decoded = json_decode($redacted, true);
        self::assertIsArray($decoded);
        self::assertSame(ApiLogRedactor::SENTINEL, $decoded['access_token']);
        self::assertSame(ApiLogRedactor::SENTINEL, $decoded['refresh_token']);
        self::assertSame(ApiLogRedactor::SENTINEL, $decoded['id_token']);
        self::assertSame('Bearer', $decoded['token_type']);
        self::assertSame(3600, $decoded['expires_in']);
        self::assertSame('user/Patient.read', $decoded['scope']);
    }

    public function testRegistrationResponseRedactsClientSecretAndRegistrationAccessToken(): void
    {
        $body = json_encode([
            'client_id' => 'cid',
            'client_secret' => 'supersecret',
            'registration_access_token' => 'ratoken',
            'client_name' => 'test app',
            'redirect_uris' => ['https://localhost/cb'],
        ]);
        self::assertIsString($body);
        $redacted = $this->redactor->redactResponse('/oauth2/default/registration', $body);
        $decoded = json_decode($redacted, true);
        self::assertIsArray($decoded);
        self::assertSame(ApiLogRedactor::SENTINEL, $decoded['client_secret']);
        self::assertSame(ApiLogRedactor::SENTINEL, $decoded['registration_access_token']);
        self::assertSame('cid', $decoded['client_id']);
        self::assertSame('test app', $decoded['client_name']);
        self::assertSame(['https://localhost/cb'], $decoded['redirect_uris']);
    }

    public function testRegistrationRequestWithOnlyDescriptiveMetadataPassesThrough(): void
    {
        $body = json_encode([
            'client_name' => 'test app',
            'redirect_uris' => ['https://localhost/cb'],
            'scope' => 'user/Patient.read',
        ]);
        self::assertIsString($body);
        $redacted = $this->redactor->redactRequest('/oauth2/default/registration', $body);
        self::assertSame($body, $redacted);
    }

    public function testRegistrationRequestWithNestedSensitiveKeyGetsRedacted(): void
    {
        $body = json_encode([
            'client_name' => 'test app',
            'jwks' => [
                'keys' => [
                    ['kid' => 'k1', 'kty' => 'RSA', 'client_secret' => 'leaked-via-nest'],
                ],
            ],
        ]);
        self::assertIsString($body);
        $redacted = $this->redactor->redactRequest('/oauth2/default/registration', $body);
        $decoded = json_decode($redacted, true);
        self::assertIsArray($decoded);
        self::assertSame('test app', $decoded['client_name']);
        self::assertIsArray($decoded['jwks']);
        self::assertIsArray($decoded['jwks']['keys']);
        self::assertIsArray($decoded['jwks']['keys'][0]);
        self::assertSame(ApiLogRedactor::SENTINEL, $decoded['jwks']['keys'][0]['client_secret']);
        self::assertSame('k1', $decoded['jwks']['keys'][0]['kid'], 'non-redacted keys preserved');
    }

    public function testTrailingSlashOnTokenUrlStillMatches(): void
    {
        $body = 'grant_type=password&username=admin&password=hunter2';
        $redacted = $this->redactor->redactRequest('/oauth2/default/token/', $body);
        parse_str($redacted, $parsed);
        self::assertSame(ApiLogRedactor::SENTINEL, $parsed['password'] ?? null);
    }

    public function testTrailingSlashOnRegistrationUrlStillMatches(): void
    {
        $body = json_encode(['client_secret' => 's', 'client_id' => 'cid']);
        self::assertIsString($body);
        $redacted = $this->redactor->redactResponse('/oauth2/default/registration/', $body);
        $decoded = json_decode($redacted, true);
        self::assertIsArray($decoded);
        self::assertSame(ApiLogRedactor::SENTINEL, $decoded['client_secret']);
        self::assertSame('cid', $decoded['client_id']);
    }

    public function testFhirUrlsPassThroughUnchanged(): void
    {
        $body = json_encode(['resourceType' => 'Patient', 'name' => [['family' => 'Smith']]]);
        self::assertIsString($body);
        self::assertSame($body, $this->redactor->redactRequest('/apis/default/fhir/Patient', $body));
        self::assertSame($body, $this->redactor->redactResponse('/apis/default/fhir/Patient', $body));
    }

    public function testQueryStringDoesNotDefeatMatch(): void
    {
        $body = json_encode(['access_token' => 't']);
        self::assertIsString($body);
        $redacted = $this->redactor->redactResponse('/oauth2/default/token?x=1', $body);
        $decoded = json_decode($redacted, true);
        self::assertIsArray($decoded);
        self::assertSame(ApiLogRedactor::SENTINEL, $decoded['access_token']);
    }

    public function testEmptyBodyReturnsEmpty(): void
    {
        self::assertSame('', $this->redactor->redactRequest('/oauth2/default/token', ''));
        self::assertSame('', $this->redactor->redactResponse('/oauth2/default/registration', ''));
    }

    public function testUnparseableBodyPassesThrough(): void
    {
        $body = 'this is neither JSON nor x-www-form-urlencoded shaped data';
        self::assertSame($body, $this->redactor->redactRequest('/oauth2/default/token', $body));
    }

    /**
     * @return iterable<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function urlProvider(): iterable
    {
        yield 'oauth2 logout query' => ['/oauth2/default/logout?id_token_hint=eyJ.x.y', '/oauth2/default/logout?[REDACTED]'];
        yield 'oauth2 authorize query' => ['/oauth2/default/authorize?state=s&nonce=n&launch=l', '/oauth2/default/authorize?[REDACTED]'];
        yield 'oauth2 without query' => ['/oauth2/default/token', '/oauth2/default/token'];
        yield 'oauth2 with empty query' => ['/oauth2/default/token?', '/oauth2/default/token?'];
        yield 'fhir query' => ['/apis/default/fhir/Patient?name=Smith', '/apis/default/fhir/Patient?name=Smith'];
        yield 'oauth2 only in query' => ['/apis/default/api/patient?next=/oauth2/x', '/apis/default/api/patient?next=/oauth2/x'];
    }

    #[DataProvider('urlProvider')]
    public function testRedactUrl(string $url, string $expected): void
    {
        self::assertSame($expected, $this->redactor->redactUrl($url));
    }
}
