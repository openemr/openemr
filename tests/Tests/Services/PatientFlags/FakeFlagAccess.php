<?php

/**
 * FlagAccess for tests: the user may see unrestricted flags and those whose access control
 * object is in $granted.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\PatientFlags;

use OpenEMR\Services\PatientFlags\FlagAccess;

final class FakeFlagAccess implements FlagAccess
{
    /** @var list<string> */
    public array $granted = [];

    public function canSee(string $acoSpec): bool
    {
        return $acoSpec === '' || in_array($acoSpec, $this->granted, true);
    }
}
