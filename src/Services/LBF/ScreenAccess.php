<?php

/**
 * Encounter and admin permission checks for the statement screens.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\LBF;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfInvalidException;
use OpenEMR\Common\Csrf\CsrfUtils;

/**
 * The real ACL and CSRF checks, or the stand-ins a test passes in.
 */
final readonly class ScreenAccess
{
    /**
     * @param (\Closure(string, string, string, string): bool)|null $allows
     * @param (\Closure(int): bool)|null                            $csrf
     */
    public function __construct(
        private ?\Closure $allows = null,
        private ?\Closure $csrf = null,
    ) {
    }

    /**
     * True when this user may use the access-control object.
     */
    public function allows(string $section, string $value, string $user = '', string $permission = ''): bool
    {
        if ($this->allows !== null) {
            return ($this->allows)($section, $value, $user, $permission);
        }

        return AclMain::aclCheckCore($section, $value, $user, $permission);
    }

    /**
     * True when the posted token matches the session.
     */
    public function csrfValid(int $type): bool
    {
        if ($this->csrf !== null) {
            return ($this->csrf)($type);
        }
        if ($type !== 0 && $type !== 1 && $type !== 2 && $type !== 4 && $type !== 5) {
            return false;
        }

        try {
            CsrfUtils::checkCsrfInput($type);
        } catch (CsrfInvalidException) {
            return false;
        }

        return true;
    }
}
