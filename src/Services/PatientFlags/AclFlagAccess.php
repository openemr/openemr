<?php

/**
 * FlagAccess backed by OpenEMR's access controls for the logged-in user.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

use OpenEMR\Common\Acl\AclMain;

final readonly class AclFlagAccess implements FlagAccess
{
    public function canSee(string $acoSpec): bool
    {
        return $acoSpec === '' || AclMain::aclCheckAcoSpec($acoSpec);
    }
}
