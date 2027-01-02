<?php

/**
 * painmap report.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) Medical Information Integration,LLC <info@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Forms\PainMap\FormPainMapController;

/* include globals.php, required. */


require_once(__DIR__ . '/../../globals.php');

/* include our smarty derived controller class. */
require('C_FormPainMap.class.php');

/**
 * @brief report function, to display a form in the 'view enounter' page, and in the medical records reports.
 */
function painmap_report($pid, $encounter, $cols, $id): void
{
    /* Create a form object. */
    $c = new FormPainMapController();
    /* Render the form. */
    echo $c->report_action($id);
}
