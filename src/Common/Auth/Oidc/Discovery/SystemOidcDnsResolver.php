<?php

/**
 * Default DNS resolver used by {@see OidcUrlValidator} in production.
 *
 * Thin wrapper around `dns_get_record(DNS_A + DNS_AAAA)`. Exists so the
 * validator can stay testable through {@see OidcDnsResolverInterface}.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Discovery;

final readonly class SystemOidcDnsResolver implements OidcDnsResolverInterface
{
    public function getRecords(string $host): array
    {
        // This is the wrapper that turns dns_get_record's `false` into an
        // exception. The `@` suppresses the warning it emits on transient
        // DNS failures (e.g. SERVFAIL); the exception reports the failure.
        $records = @dns_get_record($host, DNS_A + DNS_AAAA);
        if ($records === false) {
            throw new OidcUrlValidationException('URL host could not be resolved');
        }
        return $records;
    }
}
