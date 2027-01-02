<?php

/**
 * painmap save.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) Medical Information Integration,LLC <info@mi-squared.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/* include globals.php, required. */


require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Forms\PainMap\FormPainMapController;

CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
EncounterFormAccess::requireSaveAccess(CurrentRequest::get()->request, 'id', 'painmap');

/* include our smarty derived controller class. */
require('C_FormPainMap.class.php');

/* Create a form object. */
$c = new FormPainMapController();

/* Save the form contents . */
$c->default_action_process();

/* return to the encounter. */
@formJump();
