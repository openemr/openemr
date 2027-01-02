<?php

/**
 * prior auth form
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputInt;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Forms\PriorAuth\FormPriorAuthController;

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();

require("C_FormPriorAuth.class.php");

$c = new FormPriorAuthController();
echo $c->view_action(InputInt::of(CurrentRequest::get()->query, 'id'));
