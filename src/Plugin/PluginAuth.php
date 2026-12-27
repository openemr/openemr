<?php

/**
 * Authentication mode for modern plugin / primary-router routes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 Sherwin Gaddis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Plugin;

/**
 * Route default `_auth` values for the primary front-controller router.
 */
enum PluginAuth: string
{
    /**
     * Staff UI using the established OpenEMR session cookie.
     */
    case Session = 'session';

    /**
     * Machine clients (phone app, integrations) via OAuth2 / API token.
     */
    case Oauth = 'oauth';

    /**
     * Explicitly public. Default deny everywhere else.
     * Reserved for health canaries and similar non-PHI endpoints during rollout.
     */
    case None = 'none';
}
