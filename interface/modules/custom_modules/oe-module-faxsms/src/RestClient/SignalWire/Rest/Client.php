<?php

/**
 * Minimal SignalWire REST client shim (Compatibility / LaML Fax API).
 *
 * Self-contained replacement for the legacy `signalwire/signalwire` package,
 * reproducing only the surface the faxsms module consumes:
 *
 *     $client->fax->v1->faxes->create([...])
 *     $client->fax->v1->faxes->read([...], $limit)
 *     $client->fax->v1->faxes->getContext($sid)->fetch()
 *     $client->fax->v1->faxes->getContext($sid)->delete()
 *
 * All HTTP goes through Guzzle (bundled with OpenEMR), so the transport is
 * injectable/mockable in tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS\RestClient\SignalWire\Rest;

use GuzzleHttp\ClientInterface;

/**
 * Drop-in replacement for SignalWire\Rest\Client (fax surface only).
 */
class Client
{
    /** Exposes the ->fax->v1->faxes chain used by the faxsms controller. */
    public FaxDomain $fax;

    private readonly Transport $transport;

    /**
     * @param array<string, mixed> $options  Recognized keys: signalwireSpaceUrl
     *                                        (string) and httpClient
     *                                        (GuzzleHttp\ClientInterface).
     */
    public function __construct(string $projectId, string $apiToken, array $options = [])
    {
        $rawSpaceUrl = $options['signalwireSpaceUrl'] ?? '';
        $spaceUrl = is_string($rawSpaceUrl) ? $rawSpaceUrl : '';

        // Callers hand us an options array straight from request/config, so the
        // instanceof guard below is a real runtime check, not a tautology.
        $http = $options['httpClient'] ?? null;
        if ($http !== null && !$http instanceof ClientInterface) {
            throw new \InvalidArgumentException("'httpClient' must implement GuzzleHttp\\ClientInterface");
        }

        $this->transport = new Transport($projectId, $apiToken, $spaceUrl, $http);
        $this->fax = new FaxDomain($this->transport);
    }
}
