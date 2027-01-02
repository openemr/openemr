<?php

/**
 * painmap view.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) Medical Information Integration,LLC <info@mi-squared.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/* include globals.php, required. */


require_once(__DIR__ . '/../../globals.php');

use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Forms\PainMap\FormPainMapController;

$formId = EncounterFormAccess::requireViewAccess(CurrentRequest::get()->query, 'id', 'painmap');

/* include our smarty derived controller class. */
require('C_FormPainMap.class.php');

/* Create a form object. */
$c = new FormPainMapController();

/* Render a 'view/edit form' page. */
echo $c->view_action($formId);
