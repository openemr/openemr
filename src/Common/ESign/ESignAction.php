<?php

/**
 * The actions a request may name in the `method` parameter of the e-sign endpoint.
 *
 * Each value is the name of the controller method that answers it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\ESign;

enum ESignAction: string
{
    case IsEncounterLocked = 'esign_is_encounter_locked';
    case FormView = 'esign_form_view';
    case LogView = 'esign_log_view';
    case FormSubmit = 'esign_form_submit';
}
