<?php

/**
 * Whether an OIDC provider module is ready to sign users in.
 *
 * Sign-in treats every state but Ready as not ready, so OIDC-only login
 * fails open. Saving the globals turns OIDC-only login off only on
 * NotReady; NoProvider (the provider module is disabled) and ProbeFailed
 * may pass, so an unrelated save leaves the setting alone.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc;

enum OidcReadiness
{
    /** A provider marked itself ready. */
    case Ready;

    /** A provider answered but is not configured to sign users in. */
    case NotReady;

    /** No provider module answered. */
    case NoProvider;

    /** A provider failed while answering. */
    case ProbeFailed;

    public function isReady(): bool
    {
        return $this === self::Ready;
    }
}
