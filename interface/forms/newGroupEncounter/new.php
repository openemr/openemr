<?php

/**
 * Encounter form new script.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Amiel Elboim <amielel@matrix.co.il>
 * @author    Shachar Zilbershlag <shaharzi@matrix.co.il>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2016 Shachar Zilbershlag <shaharzi@matrix.co.il>
 * @copyright Copyright (c) 2016 Amiel Elboim <amielel@matrix.co.il>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Forms\FormAclGuard;
use OpenEMR\Core\OEGlobalsBag;

// A new encounter does not depend on the open one, so only the group and the permissions count.
FormAclGuard::assertCanSave('newGroupEncounter', 0);
EncounterFormAccess::requireOpenGroup('newGroupEncounter', ['write']);

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();


$viewmode = false;
require_once("common.php");
