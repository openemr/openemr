<?php

/**
 * MedEx Onboarding - Module Manager help dialog.
 *
 * Included by ModuleManagerListener::help_requested(); returns the help HTML
 * as a string so the listener can echo it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Core\OEGlobalsBag;

$webroot = OEGlobalsBag::getInstance()->getWebRoot();

return '<div class="row"><div class="col-12">'
    . '<h5>' . xlt('MedEx Onboarding') . '</h5>'
    . '<p>' . xlt('MedEx appointment reminders, messaging and scheduling install as a module. This onboarding module connects OpenEMR to your MedEx account, walks you through setup, and then installs MedEx.') . '</p>'
    . '<ol>'
    . '<li>' . xlt('Enable this module, then open Modules > MedEx Onboarding (administrators only).') . '</li>'
    . '<li>' . xlt('Connect an existing MedEx account or create one. Practices that used MedEx before this OpenEMR upgrade are connected automatically.') . '</li>'
    . '<li>' . xlt('Finish onboarding: practice details, providers, agreements and activation.') . '</li>'
    . '<li>' . xlt('Click Install MedEx. The package is verified against MedEx\'s release signature before it is installed.') . '</li>'
    . '</ol>'
    . '<p><a class="btn btn-primary btn-sm" href="' . attr($webroot . '/interface/modules/custom_modules/oe-module-medex/public/index.php') . '" target="_blank">'
    . xlt('Open MedEx Onboarding')
    . '</a></p></div></div>';
