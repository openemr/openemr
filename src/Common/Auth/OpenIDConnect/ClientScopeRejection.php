<?php

/**
 * Why an administrator's edit to an OAuth2 client's scopes was refused.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect;

enum ClientScopeRejection
{
    /** The client's scopes changed after the administrator's page loaded, so the edit could undo that change. */
    case ChangedSinceLoaded;
    /** The edit would leave the client with no scopes at all. */
    case NoScopes;
    /** The server does not offer the scope. */
    case UnknownScope;
    /** A public client asked for a user/ or system/ scope, which registration also refuses. */
    case ConfidentialClientOnly;
    /** A system/ scope needs the client to have a JSON Web Key Set, as at registration. */
    case SystemScopeNeedsJwks;
}
