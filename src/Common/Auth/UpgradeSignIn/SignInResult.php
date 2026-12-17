<?php

/**
 * What an upgrade page does after the sign-in looks at a request.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\UpgradeSignIn;

enum SignInResult
{
    /** The session may run this upgrade. */
    case SignedIn;
    /** No sign-in was posted. */
    case ShowForm;
    /** The posted form's token was stale. */
    case FormExpired;
    /** The credentials were wrong, or the account isn't an administrator. */
    case Rejected;
    /** The database predates the tables the password check reads. */
    case DatabaseTooOld;
    /** The account's second factor can't be checked on this page. */
    case SecondFactorUnsupported;
}
