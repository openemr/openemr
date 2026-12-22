<?php

/**
 * Isolated tests for JsonWebKeySet content checks.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\OpenIDConnect\JWT;

use GuzzleHttp\Psr7\Response;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JsonWebKeySet;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JWKValidatorException;
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Log\NullLogger;
use stdClass;

final class JsonWebKeySetTest extends TestCase
{
    public function testEmptyJwksUriResponseIsReportedAsEmpty(): void
    {
        $httpClient = $this->createStub(ClientInterface::class);
        $httpClient->method('sendRequest')->willReturn(new Response(200, [], ''));

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('JWKS content is empty or not a string');

        new JsonWebKeySet($httpClient, 'https://client.example/jwks.json', null, new NullLogger());
    }

    public function testNonStringInlineJwksIsReportedAsNotAString(): void
    {
        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('JWKS content is empty or not a string');

        new JsonWebKeySet($this->createStub(ClientInterface::class), null, ['keys' => []], new NullLogger());
    }

    public function testInvalidJsonIsReportedAsMalformed(): void
    {
        $exception = null;
        try {
            $this->keySetFromJson('<html>not json</html>');
        } catch (JWKValidatorException $caught) {
            $exception = $caught;
        }

        self::assertInstanceOf(JWKValidatorException::class, $exception);
        self::assertSame('Malformed jwks missing keys property', $exception->getMessage());
        self::assertInstanceOf(\JsonException::class, $exception->getPrevious());
    }

    public function testAcceptsASetAtTheKeyCap(): void
    {
        $json = Json::encode(['keys' => array_fill(0, JsonWebKeySet::MAX_JWKS_KEYS, ['kty' => 'RSA'])]);

        self::assertSame($json, $this->keySetFromJson($json)->contents());
    }

    public function testRejectsASetWithMoreKeysThanTheCap(): void
    {
        $keys = array_fill(0, JsonWebKeySet::MAX_JWKS_KEYS + 1, ['kty' => 'RSA']);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('JWKS holds more than 50 keys');
        $this->keySetFromJson(Json::encode(['keys' => $keys]));
    }

    public function testAcceptsKeyMembersNestedToTheDepthCap(): void
    {
        $value = 'verify';
        // The document, "keys", and the key take three levels; wrap until one level is left for the scalar.
        for ($level = 3; $level < JsonWebKeySet::MAX_JWKS_DEPTH - 1; $level++) {
            $value = [$value];
        }

        // x5c, unlike key_ops, plays no part in key selection, so the set still holds a usable key.
        $json = Json::encode(['keys' => [['kty' => 'RSA', 'x5c' => $value]]]);

        self::assertSame($json, $this->keySetFromJson($json)->contents());
    }

    public function testRejectsKeyMembersNestedDeeperThanTheCap(): void
    {
        $value = new stdClass();
        for ($level = 3; $level < JsonWebKeySet::MAX_JWKS_DEPTH; $level++) {
            $value = [$value];
        }

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('Malformed jwks missing keys property');
        $this->keySetFromJson(Json::encode(['keys' => [['kty' => 'RSA', 'key_ops' => $value]]]));
    }

    private function keySetFromJson(string $json): JsonWebKeySet
    {
        return new JsonWebKeySet($this->createStub(ClientInterface::class), null, $json, new NullLogger());
    }
}
