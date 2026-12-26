<?php

/**
 * Sentence recorded when an administrator changes a user's menu role.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

final class MenuRoleAudit
{
    /**
     * Null when the role did not change, so the caller writes no row.
     */
    public static function comment(string $label, string $username, string $from, string $to): ?string
    {
        if ($from === $to) {
            return null;
        }

        return $label . ' for ' . $username . ' changed from ' . $from . ' to ' . $to;
    }
}
