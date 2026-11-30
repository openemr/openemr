<?php

/**
 * The patient's Demographics page (patient menu: Demographics).
 *
 * Entry point only. The page is PatientSummaryEntryPoint::demographics(), with its markup in
 * templates/patient/summary/.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once(__DIR__ . '/../../globals.php');
// The Demographics layout is drawn by the layout functions (display_layout_tabs() and friends).
require_once(__DIR__ . '/../../../library/options.inc.php');

use OpenEMR\Controllers\Interface\PatientFile\Summary\PatientSummaryEntryPoint;

(new PatientSummaryEntryPoint())->demographics()->send();
