<?php

/**
 * Patient Flags administration (Admin > Practice > Patient Flags).
 *
 * Entry point only: the page is PatientFlagsAdminController, with its markup in
 * templates/super/patient_flags.html.twig.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once('../globals.php');

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Controllers\Interface\Super\PatientFlagsAdminEntryPoint;

(new PatientFlagsAdminEntryPoint())->handle(CurrentRequest::get())->send();
