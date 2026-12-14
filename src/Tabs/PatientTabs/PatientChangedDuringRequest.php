<?php

/**
 * The session's patient changed while a request for another patient was
 * running, so the request may not set its encounter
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

final class PatientChangedDuringRequest extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The patient changed during the request');
    }
}
