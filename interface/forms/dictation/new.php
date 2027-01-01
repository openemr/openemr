<?php

/**
 * Dictation form
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    cfapress <cfapress>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Robert Down <robertdown@live.com>
 * @copyright Copyright (c) 2008 cfapress <cfapress>
 * @copyright Copyright (c) 2013-2017 bradymiller <bradymiller@users.sourceforge.net>
 * @copyright Copyright (c) 2017-2023 Robert Down <robertdown@live.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 **/

require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

EncounterFormAccess::requireViewAccess(CurrentRequest::get()->query, 'id', 'dictation');

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$rootdir = OEGlobalsBag::getInstance()->getString('rootdir');

$returnurl = 'encounter_top.php';
$session = SessionWrapperFactory::getInstance()->getActiveSession();
?>
<html>
<head>
    <title><?php echo xlt("Dictation"); ?></title>

    <?php Header::setupHeader();?>
</head>
<body>
    <div class="container mt-3">
        <div class="row">
            <div class="col-12">
                <h2><?php echo xlt("Dictation"); ?></h2>
            </div>
        </div>
        <div class="row">
            <div class="col-12">
                <form name="my_form" method=post action="<?php echo $rootdir;?>/forms/dictation/save.php?mode=new" onsubmit="return top.restoreSession()">
                    <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
                        <fieldset>
                            <legend><?php echo xlt('Dictation')?></legend>
                            <div class="container">
                                <div class="form-group">
                                    <textarea name="dictation" class="form-control" cols="80" rows="15"></textarea>
                                </div>
                            </div>
                        </fieldset>
                        <fieldset>
                            <legend><?php echo xlt('Additional Notes'); ?></legend>
                            <div class="container">
                                <div class="form-group">
                                    <textarea name="additional_notes" class="form-control" cols="80" rows="5"></textarea>
                                </div>
                            </div>
                        </fieldset>
                    <div class="form-group">
                        <div class="btn-group" role="group">
                            <button type='submit' onclick='top.restoreSession()' class="btn btn-primary btn-save"><?php echo xlt('Save'); ?></button>
                            <button type="button" class="btn btn-secondary btn-cancel" onclick="top.restoreSession(); parent.closeTab(window.name, false);"><?php echo xlt('Cancel');?></button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</body>
</html>
