<?php

/**
 * Revokes tokens as another request would. RevocationProcess runs it.
 *
 * Usage: revoke-tokens.php <what> <client id> <user uuid> <refresh token id>
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\RefreshTokenRepository;
use OpenEMR\Common\Database\QueryUtils;
use Symfony\Component\Console\Output\ConsoleOutput;

// @codeCoverageIgnoreStart
// Runs in a child process, which PHPUnit's coverage doesn't see.
$arguments = $argv ?? [];
if (PHP_SAPI !== 'cli' || count($arguments) !== 5) {
    exit(1);
}

[, $what, $clientId, $userUuid, $refreshTokenId] = $arguments;

$_GET['site'] = 'default';
$ignoreAuth = true;
require_once __DIR__ . '/../../../../../../../../interface/globals.php';

$connectionId = QueryUtils::fetchSingleValue('SELECT CONNECTION_ID() AS id', 'id');
(new ConsoleOutput())->writeln('connection=' . (is_numeric($connectionId) ? (int) $connectionId : 0));

if ($what === 'client') {
    $repository = new ClientRepository();
    $client = $repository->getClientEntity($clientId);
    exit($client !== false && $repository->saveScopes($client, ['openid', 'api:oemr'], ['openid'], true) ? 0 : 1);
}
match ($what) {
    'user' => AuthUtils::revokeOAuthTokensForUserUuid($userUuid),
    'user and client' => AuthUtils::revokeOAuthTokensForUserUuidAndClient($userUuid, $clientId),
    'token' => (new RefreshTokenRepository())->revokeRefreshToken($refreshTokenId),
    default => throw new \InvalidArgumentException('Unknown revocation: ' . $what),
};
// @codeCoverageIgnoreEnd
