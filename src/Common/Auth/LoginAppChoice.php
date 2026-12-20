<?php

/**
 * Picks the app a login request asks for.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use Symfony\Component\HttpFoundation\Request;

final class LoginAppChoice
{
    /**
     * The requested `app` key, or null when the request names none that is configured.
     *
     * POST wins over the query string, as `$_REQUEST` does under the default `request_order`.
     *
     * @param array<array-key, mixed> $emrApps Configured apps keyed by option id.
     */
    public static function fromRequest(Request $request, array $emrApps): ?string
    {
        $app = $request->request->has('app')
            ? $request->request->getString('app')
            : $request->query->getString('app');
        if ($app === '' || !($emrApps[$app] ?? false)) {
            return null;
        }
        return $app;
    }
}
