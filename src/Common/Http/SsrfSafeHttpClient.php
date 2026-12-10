<?php

/**
 * PSR-18 client that sends a request only to an address SsrfSafeUrlValidator accepted.
 *
 * Validating a hostname resolves it once, and the HTTP transport would resolve
 * it again when it connects. A DNS server that answers the second lookup with
 * an internal address would get past the check. This client validates each
 * request URL with SsrfSafeUrlValidator::validateAndPin() and pins curl to the
 * addresses that passed with CURLOPT_RESOLVE, so the transport never resolves
 * the host itself. The Host header and TLS SNI keep the hostname, so
 * certificate checks still apply.
 *
 * It also refuses to follow redirects, which would reach a host nobody
 * validated, and bounds every request in time and response size.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Http;

use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Psr7\DroppingStream;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

final readonly class SsrfSafeHttpClient implements ClientInterface
{
    public const REASON_TARGET_MISMATCH = 'url host or port differs from the request target';

    private const DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    /**
     * @param GuzzleClientInterface $inner sends the request; must use Guzzle's curl handler (its default),
     *   since only curl applies the pin
     * @param SsrfSafeUrlValidator $validator decides which schemes and addresses the client may reach
     * @param positive-int $maxResponseBytes the transfer fails once the body exceeds this size
     */
    public function __construct(
        private GuzzleClientInterface $inner,
        private SsrfSafeUrlValidator $validator,
        private int $maxResponseBytes,
        private float $connectTimeoutSeconds = 5.0,
        private float $timeoutSeconds = 10.0,
    ) {
    }

    /**
     * @throws SsrfBlockedException when the validator rejects the URL
     * @throws \Psr\Http\Client\ClientExceptionInterface when the transfer fails or the body is too large
     */
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $uri = $request->getUri();
        $pin = $this->validator->validateAndPin((string) $uri);
        if ($pin['reason'] !== null) {
            throw new SsrfBlockedException($pin['reason'], $request);
        }

        // The validator parses with parse_url() and Guzzle with its own Uri
        // class. If they disagree about the host or port, the pin would not
        // apply to the connection curl makes, so refuse instead.
        if (!self::matchesTarget($uri, $pin['host'], $pin['port'])) {
            throw new SsrfBlockedException(self::REASON_TARGET_MISMATCH, $request);
        }

        $curl = [CURLOPT_MAXFILESIZE_LARGE => $this->maxResponseBytes];
        if ($pin['ips'] !== []) {
            $curl[CURLOPT_RESOLVE] = [self::resolveEntry($pin['host'], $pin['port'], $pin['ips'])];
        }

        return $this->inner->send($request, [
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::HTTP_ERRORS => false,
            // A proxy resolves the host itself and ignores the pin, so connect
            // directly even when the client or the environment names a proxy.
            RequestOptions::PROXY => '',
            RequestOptions::CONNECT_TIMEOUT => $this->connectTimeoutSeconds,
            RequestOptions::TIMEOUT => $this->timeoutSeconds,
            // curl's size limit trusts Content-Length; this sink also stops a
            // chunked or compressed body, by refusing bytes past the limit,
            // which makes curl abort the transfer.
            RequestOptions::SINK => new DroppingStream(Utils::streamFor(), $this->maxResponseBytes),
            'curl' => $curl,
        ]);
    }

    private static function matchesTarget(UriInterface $uri, string $host, int $port): bool
    {
        $uriHost = $uri->getHost();
        if (str_starts_with($uriHost, '[') && str_ends_with($uriHost, ']')) {
            $uriHost = substr($uriHost, 1, -1);
        }
        $uriPort = $uri->getPort() ?? self::DEFAULT_PORTS[strtolower($uri->getScheme())] ?? null;

        return strcasecmp($uriHost, $host) === 0 && $uriPort === $port;
    }

    /**
     * List every address in one entry: curl keeps only the last entry for a host and port.
     *
     * @param non-empty-list<string> $ips
     */
    private static function resolveEntry(string $host, int $port, array $ips): string
    {
        $addresses = array_map(
            static fn(string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip,
            $ips,
        );

        return $host . ':' . $port . ':' . implode(',', $addresses);
    }
}
