<?php

/**
 * MedEx Onboarding - HTTPS client for the MedEx onboarding API.
 *
 * Outbound only: this module calls MedEx; MedEx never calls back into OpenEMR.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\MedExOnboarding;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\GuzzleException;

final class Client
{
    public const API_BASE = 'https://api.hipaabank.net/cart/upload/index.php?route=api/oemr/';
    private const USER_AGENT = 'OpenEMR-MedEx-Onboarding/1.1';

    /**
     * POST form fields to an API route and decode the JSON reply.
     *
     * @param array<string,mixed> $fields
     * @return array<string,mixed> always has 'success'; on failure also 'error'
     */
    public function post(string $route, array $fields = [], int $timeout = 30): array
    {
        try {
            $client = new GuzzleClient([
                'timeout' => $timeout,
                'connect_timeout' => 10,
                'verify' => true,
                'headers' => [
                    'Accept' => 'application/json',
                    'User-Agent' => self::USER_AGENT,
                ],
            ]);
            $response = $client->post(self::API_BASE . rawurlencode($route), [
                'form_params' => $fields,
            ]);
            $body = (string) $response->getBody();
        } catch (GuzzleException $e) {
            return ['success' => false, 'error' => 'MedEx could not be reached (' . $e->getMessage() . ').'];
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return ['success' => false, 'error' => 'MedEx sent an unexpected reply.'];
        }
        /** @var array<string,mixed> $decoded */
        $decoded['success'] = ($decoded['success'] ?? false) === true;
        return $decoded;
    }

    /**
     * POST to a route that streams a file and save it to $dest.
     *
     * @param array<string,mixed> $fields
     * @return array{ok:bool,error:string}
     */
    public function download(string $route, array $fields, string $dest, int $timeout = 180): array
    {
        $fp = fopen($dest, 'wb');
        if ($fp === false) {
            return ['ok' => false, 'error' => 'Could not create a temporary file.'];
        }
        try {
            $client = new GuzzleClient([
                'timeout' => $timeout,
                'connect_timeout' => 10,
                'verify' => true,
                'headers' => ['User-Agent' => self::USER_AGENT],
            ]);
            $response = $client->post(self::API_BASE . rawurlencode($route), [
                'form_params' => $fields,
                'sink' => $fp,
            ]);
            $type = $response->getHeaderLine('Content-Type');
        } catch (GuzzleException $e) {
            if (is_resource($fp)) {
                fclose($fp);
            }
            return ['ok' => false, 'error' => 'Download failed (' . $e->getMessage() . ').'];
        }
        if (is_resource($fp)) {
            fclose($fp);
        }

        if (stripos($type, 'application/zip') === false) {
            $contents = file_get_contents($dest);
            $reply = is_string($contents) ? json_decode($contents, true) : null;
            $error = 'Download refused.';
            if (is_array($reply) && isset($reply['error']) && is_string($reply['error'])) {
                $error = $reply['error'];
            }
            return ['ok' => false, 'error' => $error];
        }
        return ['ok' => true, 'error' => ''];
    }
}
