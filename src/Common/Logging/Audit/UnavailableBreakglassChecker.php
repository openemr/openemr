<?php

/**
 * Break-glass check used when the audit database cannot be opened.
 *
 * Membership cannot be queried, so any signed-in user is treated as
 * break-glass. The caller still requires gbl_force_log_breakglass.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

use OpenEMR\Common\Logging\BreakglassCheckerInterface;

final class UnavailableBreakglassChecker implements BreakglassCheckerInterface
{
    public function isBreakglassUser(string $username): bool
    {
        return $username !== '';
    }
}
