<?php

/**
 * Which scopes an administrator may give an existing OAuth2 client.
 *
 * A scope being added must pass the checks dynamic registration applies (AuthorizationController):
 * the server must offer it, a public client may not hold user/ or system/ scopes, and a system/
 * scope needs a JSON Web Key Set. A scope the client already holds may stay even if the server no
 * longer offers it, so an edit never has to remove something the administrator didn't touch.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect;

use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ScopeRepository;

final readonly class ClientScopeEditPolicy
{
    public function __construct(private ScopeRepository $scopeRepository)
    {
    }

    /**
     * @param list<string> $requested every scope the client should hold after the edit
     * @param list<string> $expected the scopes the administrator's page showed
     * @throws ClientScopeRejectedException
     */
    public function change(ClientEntity $client, array $requested, array $expected): ClientScopeChange
    {
        $previous = self::currentScopes($client);
        if ($expected !== $previous) {
            throw new ClientScopeRejectedException(ClientScopeRejection::ChangedSinceLoaded, '');
        }
        $scopes = array_values(array_unique($requested));
        if ($scopes === []) {
            throw new ClientScopeRejectedException(ClientScopeRejection::NoScopes, '');
        }
        $added = array_values(array_diff($scopes, $previous));
        foreach ($added as $scope) {
            $rejection = $this->rejectionFor($client, $scope);
            if ($rejection instanceof ClientScopeRejection) {
                throw new ClientScopeRejectedException($rejection, $scope);
            }
        }
        return new ClientScopeChange($previous, $scopes, $added, array_values(array_diff($previous, $scopes)));
    }

    /**
     * The scopes the server offers that this client could be given and does not hold yet.
     *
     * @param list<string> $serverScopes
     * @return list<string>
     */
    public function addableScopes(ClientEntity $client, array $serverScopes): array
    {
        $current = self::currentScopes($client);
        return array_values(array_filter(
            array_unique($serverScopes),
            fn (string $scope): bool => !in_array($scope, $current, true) && $this->rejectionFor($client, $scope) === null,
        ));
    }

    public function rejectionFor(ClientEntity $client, string $scope): ?ClientScopeRejection
    {
        // The client's scopes are stored space-separated, so a scope with whitespace would load
        // back as several scopes that none of the checks below have seen.
        if (preg_match('/\s/', $scope) === 1) {
            return ClientScopeRejection::UnknownScope;
        }
        $entity = $this->scopeRepository->getScopeEntityByIdentifier($scope);
        if ($entity === null) {
            return ClientScopeRejection::UnknownScope;
        }
        $context = $entity->getContext();
        if (!self::isConfidential($client) && in_array($context, ['user', 'system'], true)) {
            return ClientScopeRejection::ConfidentialClientOnly;
        }
        if ($context === 'system' && !self::hasJwks($client)) {
            return ClientScopeRejection::SystemScopeNeedsJwks;
        }
        return null;
    }

    /**
     * @return list<string>
     */
    private static function currentScopes(ClientEntity $client): array
    {
        $scopes = $client->getScopes();
        return is_array($scopes) ? array_values(array_filter($scopes, is_string(...))) : [];
    }

    private static function isConfidential(ClientEntity $client): bool
    {
        // The flag arrives from the database as a string or int, depending on the driver.
        return in_array($client->isConfidential(), [true, 1, '1'], true);
    }

    private static function hasJwks(ClientEntity $client): bool
    {
        return ($client->getJwks() ?? '') !== '' || ($client->getJwksUri() ?? '') !== '';
    }
}
