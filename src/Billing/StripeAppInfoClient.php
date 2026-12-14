<?php

/**
 * Adds OpenEMR application identification to Omnipay Stripe requests.
 *
 * omnipay/stripe builds its own HTTP headers and does not use stripe-php,
 * so Stripe::setAppInfo() never reaches these requests. This client wraps
 * the Omnipay HTTP client and adds the two headers stripe-php builds from
 * setAppInfo(), so Stripe can identify OpenEMR on Omnipay calls too.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Steve-Wiig <322563348+Steve-Wiig@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Steve-Wiig
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use Omnipay\Common\Http\ClientInterface;
use OpenEMR\Core\OEGlobalsBag;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

final readonly class StripeAppInfoClient implements ClientInterface
{
    public function __construct(
        private ClientInterface $inner,
        private string $version,
    ) {
    }

    /**
     * The OpenEMR version string sent to Stripe as the application version.
     *
     * Built from the published version globals rather than VersionFile::load(),
     * which re-evaluates version.php and mints a fresh cache-buster in dev.
     */
    public static function openemrVersion(): string
    {
        $bag = OEGlobalsBag::getInstance();
        return $bag->getString('v_major') . '.'
            . $bag->getString('v_minor') . '.'
            . $bag->getString('v_patch') . $bag->getString('v_tag');
    }

    /**
     * @param string                                $method
     * @param string|UriInterface                   $uri
     * @param array<mixed>                          $headers
     * @param resource|string|StreamInterface|null  $body
     * @param string                                $protocolVersion
     * @return ResponseInterface
     */
    public function request($method, $uri, array $headers = [], $body = null, $protocolVersion = '1.1'): ResponseInterface
    {
        $appAgent = 'OpenEMR/' . $this->version . ' (https://www.open-emr.org)';
        $existing = '';
        foreach ($headers as $name => $value) {
            if (!is_string($name) || strtolower($name) !== 'user-agent') {
                continue;
            }
            if (is_string($value)) {
                $existing = $value;
            } elseif (is_array($value)) {
                $first = $value[0] ?? '';
                $existing = is_string($first) ? $first : '';
            }
            unset($headers[$name]);
        }
        $headers['User-Agent'] = $existing === '' ? $appAgent : $existing . ' ' . $appAgent;
        $headers['X-Stripe-Client-User-Agent'] = json_encode([
            'application' => [
                'name' => 'OpenEMR',
                'version' => $this->version,
                'url' => 'https://www.open-emr.org',
            ],
        ], JSON_THROW_ON_ERROR);

        return $this->inner->request($method, $uri, $headers, $body, $protocolVersion);
    }
}
