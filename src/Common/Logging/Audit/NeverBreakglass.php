<?php

/**
 * Break-glass check used when the audit database cannot be opened.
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

final class NeverBreakglass implements BreakglassCheckerInterface
{
    public function isBreakglassUser(string $username): bool
    {
        return false;
    }
}
