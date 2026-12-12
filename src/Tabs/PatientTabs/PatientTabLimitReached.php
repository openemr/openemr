<?php

/**
 * Opening another patient would go over the most patients a user may have open.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tabs\PatientTabs;

final class PatientTabLimitReached extends \RuntimeException
{
    public function __construct(public readonly int $max)
    {
        parent::__construct('The most patients that may be open at once are already open');
    }
}
