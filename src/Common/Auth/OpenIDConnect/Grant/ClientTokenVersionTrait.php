<?php

/**
 * Reads a client's token version before League checks the client's secret.
 *
 * League's AbstractGrant::validateClient() checks the secret first and loads the client second. A
 * secret replaced between the two would leave the request holding the new version, and so able to
 * save tokens it earned with the old secret.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect\Grant;

use League\OAuth2\Server\Exception\OAuthServerException;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use Psr\Http\Message\ServerRequestInterface;

trait ClientTokenVersionTrait
{
    /**
     * @return ?int null when the request names no known client, which authentication then rejects
     * @throws OAuthServerException when the request carries no usable client credentials
     */
    private function readTokenVersion(ServerRequestInterface $request): ?int
    {
        $clientId = $this->getClientCredentials($request)[0] ?? null;
        if (!is_string($clientId)) {
            return null;
        }
        $client = $this->clientRepository->getClientEntity($clientId);
        return $client instanceof ClientEntity ? $client->getTokenVersion() : null;
    }
}
