<?php

/**
 * vitals save.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputInt;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Forms\Vitals\FormVitalsController;

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();

require_once "C_FormVitals.class.php";

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

$c = new FormVitalsController();
$c->default_action_process();

$validationErrors = $session->get('vitals_validation_errors');
if ($validationErrors !== null && $validationErrors !== []) {
    $formUrl = OEGlobalsBag::getInstance()->getWebRoot() . '/interface/forms/vitals/new.php?' . QueryString::build(['id' => InputInt::of(CurrentRequest::get()->request, 'id') ?? 0]);
    formJump($formUrl);
} else {
    formJump();
}
