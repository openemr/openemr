<?php

/**
 * Reads the facility a browser remembered for the login form.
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

final class LoginFacilityCookie
{
    /**
     * The remembered `pc_facility` value, or null when the site ignores it or the cookie is not a string.
     *
     * A malformed cookie counts as absent so the form still renders and "My default facility" stays selectable.
     */
    public static function fromRequest(Request $request, bool $enabled): ?string
    {
        $cookie = $request->cookies->all()['pc_facility'] ?? null;
        if ($enabled && is_string($cookie)) {
            return $cookie;
        }
        return null;
    }
}
