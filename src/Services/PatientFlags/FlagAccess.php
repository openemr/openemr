<?php

/**
 * Decides which flags the current user may see, from each flag's access control object.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

interface FlagAccess
{
    /**
     * @param string $acoSpec the flag's section|value, or empty for no restriction
     */
    public function canSee(string $acoSpec): bool;
}
