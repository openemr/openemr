<?php

/**
 * Direct coverage for JsonWebKeyParser.
 *
 * Every RFC 7662 introspection call and refresh-token consumer
 * goes through one of its three public methods. The parser's
 * clock is frozen, so expiry is checked against a fixed instant.
 *
 * Setup generates a fresh RSA key pair per test via RsaTestKeyPair,
 * so there is no committed key fixture. The encryption key is a
 * constant so RefreshTokenBlobBuilder and the parser share one
 * defuse/php-encryption password.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\OpenIDConnect\JWT;

use Lcobucci\Clock\FrozenClock;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JsonWebKeyParser;
use OpenEMR\Tests\Support\Crypto\RsaTestKeyPair;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class JsonWebKeyParserTest extends TestCase
{
    private const ENCRYPTION_KEY = 'def00000-test-encryption-password-32bytesABCD';

    /** The parser's clock is frozen here, and every token time is set relative to it. */
    private const NOW = '2026-06-01T12:00:00+00:00';

    /** @var non-empty-string */
    private string $publicKeyFile;
    /** @var non-empty-string */
    private string $privateKeyPem;
    /** @var non-empty-string */
    private string $publicKeyPem;
    private JsonWebKeyParser $parser;
    private RefreshTokenBlobBuilder $refreshTokens;

    protected function setUp(): void
    {
        $keyPair = RsaTestKeyPair::generate();
        $this->privateKeyPem = $keyPair->privateKeyPem;
        $this->publicKeyPem = $keyPair->publicKeyPem;

        // Public key on disk because JsonWebKeyParser uses
        // InMemory::file() — needs a real path, not raw PEM.
        $filesystem = new Filesystem();
        $publicKeyFile = $filesystem->tempnam(sys_get_temp_dir(), 'jwkp-pub-', '.pem');
        self::assertNotSame('', $publicKeyFile);
        $this->publicKeyFile = $publicKeyFile;
        $filesystem->dumpFile($this->publicKeyFile, $this->publicKeyPem);

        $clock = new FrozenClock(self::now());
        $this->parser = new JsonWebKeyParser(self::ENCRYPTION_KEY, $this->publicKeyFile, $clock);
        $this->refreshTokens = new RefreshTokenBlobBuilder(self::ENCRYPTION_KEY, $clock);
    }

    protected function tearDown(): void
    {
        if (isset($this->publicKeyFile)) {
            (new Filesystem())->remove($this->publicKeyFile);
        }
    }

    // -----------------------------------------------------------------
    // parseRefreshToken — decrypt + unpack contract
    // -----------------------------------------------------------------

    public function testParseRefreshTokenThrowsOnEmptyInput(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Token cannot be empty');

        $this->parser->parseRefreshToken('');
    }

    public function testParseRefreshTokenReturnsActiveStatusForFreshToken(): void
    {
        // Future expire_time → active. Pin every claim the
        // RFC 7662 introspection response derives from this method
        // (scope/exp/sub/jti/client_id) so a refactor that drops a
        // mapping is loud.
        $blob = $this->refreshTokens->build([
            'scopes' => ['openid', 'api:fhir'],
            'expire_time' => self::now()->getTimestamp() + 3600,
            'user_id' => 'user-uuid-fresh',
            'refresh_token_id' => 'jti-fresh',
            'client_id' => 'client-id-fresh',
        ]);

        $result = $this->parser->parseRefreshToken($blob);

        self::assertTrue($result['active']);
        self::assertSame('active', $result['status']);
        self::assertSame(['openid', 'api:fhir'], $result['scope']);
        self::assertSame('user-uuid-fresh', $result['sub']);
        self::assertSame('jti-fresh', $result['jti']);
        self::assertSame('client-id-fresh', $result['client_id']);
    }

    public function testParseRefreshTokenMarksExpiredTokenInactive(): void
    {
        // expire_time strictly in the past — must surface as
        // active:false, status:'expired'. RFC 7662 contract.
        $blob = $this->refreshTokens->build([
            'expire_time' => self::now()->getTimestamp() - 60,
        ]);

        $result = $this->parser->parseRefreshToken($blob);

        self::assertFalse($result['active']);
        self::assertSame('expired', $result['status']);
    }

    public function testParseRefreshTokenThrowsWhenDecryptedWithWrongKey(): void
    {
        // Build a blob with a *different* encryption key. The parser's
        // decrypt() should fail to authenticate — the underlying
        // defuse/php-encryption library throws on tampered/wrong-key
        // input. RFC 7662 callers map any throw here to active:false,
        // but the throw has to actually fire — silent acceptance of a
        // malformed/wrong-key token would let an attacker replay
        // arbitrary content.
        $foreign = new RefreshTokenBlobBuilder(
            'def00000-DIFFERENT-encryption-password-32B',
            new FrozenClock(self::now()),
        );
        $blob = $foreign->build(['user_id' => 'attacker']);

        $this->expectException(\Throwable::class);

        $this->parser->parseRefreshToken($blob);
    }

    // -----------------------------------------------------------------
    // parseAccessToken — JWT signature + expiry contract
    // -----------------------------------------------------------------

    public function testParseAccessTokenThrowsOnEmptyInput(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Token cannot be empty');

        $this->parser->parseAccessToken('');
    }

    public function testParseAccessTokenPropagatesParseFailureForMalformedJwt(): void
    {
        // Pin the actual contract: parseAccessToken does NOT wrap
        // lcobucci's Parser::parse() in try/catch — only the later
        // validate() call is caught. So a malformed JWT (bad base64,
        // wrong shape) throws and propagates. The TokenIntrospection
        // controller's outer Throwable catch turns this into RFC 7662
        // active:false; this test pins that the throw actually
        // happens, so a refactor that silently absorbs parse failures
        // (and accepts garbage tokens as "active") would fail here.
        $this->expectException(\Throwable::class);

        $this->parser->parseAccessToken('not.a.jwt');
    }

    public function testParseAccessTokenReturnsFailedVerificationForWrongKeySignature(): void
    {
        // Build a JWT signed with a *different* RSA keypair. The
        // parser tries to verify against $this->publicKeyFile and
        // fails — should yield failed_verification, not throw.
        $foreignKeyPair = RsaTestKeyPair::generate();

        $jwt = $this->buildJwtWithKeys(
            $foreignKeyPair->privateKeyPem,
            $foreignKeyPair->publicKeyPem,
            ['exp' => self::now()->modify('+1 hour')],
        );

        $result = $this->parser->parseAccessToken($jwt);

        self::assertFalse($result['active']);
        self::assertSame('failed_verification', $result['status']);
    }

    public function testParseAccessTokenMarksExpiredJwtInactive(): void
    {
        // Valid signature, but exp in the past. The expiry check
        // must override the active:true default even though
        // signature validation succeeded.
        $jwt = $this->buildJwt([
            'exp' => self::now()->modify('-10 minutes'),
            'nbf' => self::now()->modify('-1 hour'),
            'iat' => self::now()->modify('-1 hour'),
        ]);

        $result = $this->parser->parseAccessToken($jwt);

        self::assertFalse($result['active']);
        self::assertSame('expired', $result['status']);
    }

    public function testParseAccessTokenReturnsActiveForValidSignedNonExpiredJwt(): void
    {
        $jwt = $this->buildJwt([
            'exp' => self::now()->modify('+1 hour'),
        ]);

        $result = $this->parser->parseAccessToken($jwt);

        self::assertTrue($result['active']);
        self::assertSame('active', $result['status']);
        self::assertSame('user-sub-abc', $result['sub']);
        self::assertSame('jti-test-123', $result['jti']);
    }

    public function testParseAccessTokenMarksJwtInactiveFromItsExp(): void
    {
        // The drift tolerance covers nbf and iat, not exp.
        $jwt = $this->buildJwt([
            'exp' => self::now(),
            'nbf' => self::now()->modify('-1 hour'),
            'iat' => self::now()->modify('-1 hour'),
        ]);

        $result = $this->parser->parseAccessToken($jwt);

        self::assertFalse($result['active']);
        self::assertSame('expired', $result['status']);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function futureClaimProvider(): array
    {
        return [
            'nbf' => ['nbf'],
            'iat' => ['iat'],
        ];
    }

    #[DataProvider('futureClaimProvider')]
    public function testParseAccessTokenMarksJwtNotYetValidPastTheDrift(string $claim): void
    {
        $jwt = $this->buildJwt([
            $claim => self::now()->modify('+2 minutes'),
            'exp' => self::now()->modify('+1 hour'),
        ]);

        $result = $this->parser->parseAccessToken($jwt);

        self::assertFalse($result['active']);
        self::assertSame('not_yet_valid', $result['status']);
    }

    #[DataProvider('futureClaimProvider')]
    public function testParseAccessTokenAcceptsFutureClaimWithinTheDrift(string $claim): void
    {
        $jwt = $this->buildJwt([
            $claim => self::now()->modify('+30 seconds'),
            'exp' => self::now()->modify('+1 hour'),
        ]);

        $result = $this->parser->parseAccessToken($jwt);

        self::assertTrue($result['active']);
        self::assertSame('active', $result['status']);
    }

    public function testParseAccessTokenMarksJwtWithoutExpInvalid(): void
    {
        $jwt = $this->buildJwt(['exp' => null]);

        $result = $this->parser->parseAccessToken($jwt);

        self::assertFalse($result['active']);
        self::assertSame('invalid', $result['status']);
    }

    // -----------------------------------------------------------------
    // getTokenHintFromToken — string-shape heuristic
    // -----------------------------------------------------------------

    public function testGetTokenHintIdentifiesAccessTokenByThreePartDotShape(): void
    {
        // Three dot-separated parts is the JWT shape per RFC 7519 §3.
        // Doesn't mean the token is *valid* — just that the format
        // advertises itself as JWT. The hint guides downstream
        // dispatch to parseAccessToken vs parseRefreshToken.
        self::assertSame(
            'access_token',
            $this->parser->getTokenHintFromToken('header.payload.signature'),
        );
    }

    public function testGetTokenHintIdentifiesRefreshTokenByNonJwtShape(): void
    {
        // Encrypted refresh-token blobs are defuse/php-encryption
        // ciphertext — single base64-encoded blob, not 3 parts.
        self::assertSame(
            'refresh_token',
            $this->parser->getTokenHintFromToken('opaque-encrypted-blob-no-dots'),
        );
        // Two-part input is also classified as refresh_token (fewer
        // than 3 parts → not JWT).
        self::assertSame(
            'refresh_token',
            $this->parser->getTokenHintFromToken('two.parts'),
        );
    }

    public function testGetTokenHintThrowsOnEmptyInput(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Token cannot be empty');

        $this->parser->getTokenHintFromToken('');
    }

    // -----------------------------------------------------------------
    // JWT-builder helpers
    // -----------------------------------------------------------------

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW);
    }

    /**
     * Build an access-token-shaped JWT signed with the test fixture's
     * private key. Defaults match what JsonWebKeyParser unpacks; tests
     * override specific claims (mainly `exp`).
     *
     * @param array<string, mixed> $opts
     */
    private function buildJwt(array $opts = []): string
    {
        return $this->buildJwtWithKeys($this->privateKeyPem, $this->publicKeyPem, $opts);
    }

    /**
     * @param non-empty-string $privateKeyPem
     * @param non-empty-string $publicKeyPem
     * @param array<string, mixed> $opts
     */
    private function buildJwtWithKeys(string $privateKeyPem, string $publicKeyPem, array $opts = []): string
    {
        $config = Configuration::forAsymmetricSigner(
            new Sha256(),
            InMemory::plainText($privateKeyPem),
            InMemory::plainText($publicKeyPem),
        );

        $now = self::now();
        $iat = $opts['iat'] ?? $now;
        $nbf = $opts['nbf'] ?? $now;
        // An explicit null exp leaves the claim out.
        $exp = array_key_exists('exp', $opts) ? $opts['exp'] : $now->modify('+5 minutes');
        self::assertInstanceOf(\DateTimeImmutable::class, $iat);
        self::assertInstanceOf(\DateTimeImmutable::class, $nbf);

        $builder = $config->builder()
            ->issuedAt($iat)
            ->canOnlyBeUsedAfter($nbf);
        if ($exp !== null) {
            self::assertInstanceOf(\DateTimeImmutable::class, $exp);
            $builder = $builder->expiresAt($exp);
        }
        $token = $builder
            ->relatedTo('user-sub-abc')
            ->permittedFor('https://example.test/fhir')
            ->issuedBy('https://example.test/oauth2')
            ->identifiedBy('jti-test-123')
            ->withClaim('scopes', ['openid', 'api:fhir'])
            ->getToken($config->signer(), $config->signingKey());

        return $token->toString();
    }
}
