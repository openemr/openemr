<?php

/**
 * Saves a change made in the Patient Flags card on the patient dashboard.
 *
 * Entry point only: the work is PatientFlagsCardController, which sends the browser back to
 * demographics.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once('../../globals.php');

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Controllers\Interface\PatientFile\PatientFlagsCardEntryPoint;

(new PatientFlagsCardEntryPoint())->handle(CurrentRequest::get())->send();
