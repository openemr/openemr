<?php

/**
 * Builds encrypted refresh-token blobs for JsonWebKeyParser tests.
 *
 * It uses the same CryptTrait as JsonWebKeyParser, so a blob built
 * here decrypts through the parser when both share an encryption key.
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

use League\OAuth2\Server\CryptTrait;
use OpenEMR\Common\Utils\Json;
use Psr\Clock\ClockInterface;

final class RefreshTokenBlobBuilder
{
    use CryptTrait;

    public function __construct(string $encryptionKey, private readonly ClockInterface $clock)
    {
        $this->setEncryptionKey($encryptionKey);
    }

    /**
     * @param array<string, mixed> $claims Overrides for the default payload, which expires an hour from the clock's now
     */
    public function build(array $claims = []): string
    {
        $defaults = [
            'scopes' => ['openid', 'api:fhir'],
            'expire_time' => $this->clock->now()->getTimestamp() + 3600,
            'user_id' => 'default-user-id',
            'refresh_token_id' => 'default-jti',
            'client_id' => 'default-client',
        ];
        return $this->encrypt(Json::encode(array_merge($defaults, $claims)));
    }
}
