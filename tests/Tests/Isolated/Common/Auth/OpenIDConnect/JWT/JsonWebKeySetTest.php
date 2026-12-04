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
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Log\NullLogger;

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
}
