<?php

/**
 * painmap save.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) Medical Information Integration,LLC <info@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Forms\PainMap\FormPainMapController;

/* include globals.php, required. */


require_once(__DIR__ . "/../../globals.php");

/* include our smarty derived controller class. */
require('C_FormPainMap.class.php');

/* Create a form object. */
$c = new FormPainMapController();

/* Save the form contents . */
$c->default_action_process();

/* return to the encounter. */
@formJump();
