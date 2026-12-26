<?php

/**
 * Why SsrfSafeHttpClient refused to send a request.
 *
 * The backing values are SsrfSafeUrlValidator's reason strings, so a validator
 * reason maps with from(). They may describe internal network layout, so log
 * them rather than show them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Http;

enum SsrfBlockReason: string
{
    case Empty = SsrfSafeUrlValidator::REASON_EMPTY;
    case Malformed = SsrfSafeUrlValidator::REASON_MALFORMED;
    case MissingScheme = SsrfSafeUrlValidator::REASON_MISSING_SCHEME;
    case MissingHost = SsrfSafeUrlValidator::REASON_MISSING_HOST;
    case DisallowedScheme = SsrfSafeUrlValidator::REASON_DISALLOWED_SCHEME;
    case Userinfo = SsrfSafeUrlValidator::REASON_USERINFO;
    case Loopback = SsrfSafeUrlValidator::REASON_LOOPBACK;
    case PrivateNetwork = SsrfSafeUrlValidator::REASON_PRIVATE_NETWORK;
    case LinkLocal = SsrfSafeUrlValidator::REASON_LINK_LOCAL;
    case CloudMetadata = SsrfSafeUrlValidator::REASON_CLOUD_METADATA;
    case Reserved = SsrfSafeUrlValidator::REASON_RESERVED;
    case DnsUnresolvable = SsrfSafeUrlValidator::REASON_DNS_UNRESOLVABLE;
    case DnsUnsafe = SsrfSafeUrlValidator::REASON_DNS_UNSAFE;
    /** The validator and Guzzle parsed a different host or port, so the pin would not apply. */
    case TargetMismatch = 'url host or port differs from the request target';
    /** The host is not an IP literal and the validator returned no addresses, so curl would resolve it unchecked. */
    case UnpinnedHost = 'url host is not an ip literal and the validator returned no addresses to pin';
}
