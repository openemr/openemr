<?php

/**
 * The encounter belongs to another patient than the request's
 * (PatientTabService::setMainEncounter()).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tabs\PatientTabs;

final class EncounterNotForPatient extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('That encounter belongs to another patient');
    }
}
