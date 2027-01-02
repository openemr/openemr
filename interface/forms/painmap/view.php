<?php

/**
 * painmap view.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) Medical Information Integration,LLC <info@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/* include globals.php, required. */


require_once(__DIR__ . '/../../globals.php');

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputInt;
use OpenEMR\Forms\PainMap\FormPainMapController;

/* include our smarty derived controller class. */
require('C_FormPainMap.class.php');

/* Create a form object. */
$c = new FormPainMapController();

/* Render a 'view/edit form' page. */
echo $c->view_action(InputInt::of(CurrentRequest::get()->query, 'id'));
