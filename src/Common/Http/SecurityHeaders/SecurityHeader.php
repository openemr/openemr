<?php

/**
 * The security headers OpenEMR manages
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Http\SecurityHeaders;

enum SecurityHeader: string
{
    case ContentSecurityPolicy = 'Content-Security-Policy';
    case ContentTypeOptions = 'X-Content-Type-Options';
    case FrameOptions = 'X-Frame-Options';
    case PermissionsPolicy = 'Permissions-Policy';
    case ReferrerPolicy = 'Referrer-Policy';
    case StrictTransportSecurity = 'Strict-Transport-Security';

    /** Null means OpenEMR sends the header only when the site configures it. */
    public function defaultValue(): ?string
    {
        return match ($this) {
            // Browsers ignore X-Frame-Options when a policy has frame-ancestors,
            // so a default here would loosen a DENY from a page or the server.
            self::ContentSecurityPolicy => null,
            self::ContentTypeOptions => 'nosniff',
            self::FrameOptions => 'SAMEORIGIN',
            // Camera, microphone and screen capture are left out: naming them
            // here would stop telehealth modules delegating them to an iframe.
            self::PermissionsPolicy => 'accelerometer=(), geolocation=(self), gyroscope=(), magnetometer=(), midi=()',
            self::ReferrerPolicy => 'strict-origin-when-cross-origin',
            // Browsers remember this one, so a site without working HTTPS
            // would lock its users out.
            self::StrictTransportSecurity => null,
        };
    }

    public function environmentVariable(): string
    {
        return 'OPENEMR__HEADER_' . strtoupper(str_replace('-', '_', $this->value));
    }
}
