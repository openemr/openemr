<?php

/**
 * The user may not open this patient's chart (a ViewEvent listener, such as
 * the PatientFilter module, refused it).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tabs\PatientTabs;

final class PatientNotViewable extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('That patient may not be viewed');
    }
}
