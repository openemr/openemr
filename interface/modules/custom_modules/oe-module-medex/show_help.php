<?php

/**
 * MedEx Onboarding - Module Manager help dialog.
 *
 * Included by ModuleManagerListener::help_requested(); returns the help HTML
 * as a string so the listener can show it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Core\OEGlobalsBag;

$webroot = OEGlobalsBag::getInstance()->getWebRoot();

$features = [
    xl('Reminders by SMS/WhatsApp, phone and email'),
    xl('Secure Chat'),
    xl('TeleHealth'),
    xl('A modern scheduler'),
    xl('Patient self-rescheduling'),
    xl('Wait List / cancellation list'),
    xl('Secure photo uploads'),
    xl('PDF auto-filler'),
    xl('Secure calendar feeds to external devices'),
];
$featureList = '';
foreach ($features as $feature) {
    $featureList .= '<li>' . text($feature) . '</li>';
}

$steps = [
    xl('Enable this module in Modules > Manage Modules (administrators only), then open Modules > MedEx Onboarding.'),
    xl('Connect an existing MedEx account or create one. Practices that used MedEx before this OpenEMR upgrade are connected automatically.'),
    xl('Finish onboarding: practice details, providers, agreements and activation.'),
    xl('Click Install MedEx. The package is verified against MedEx\'s release signature before it is installed, then log out and back in to see MedEx in your menus.'),
];
$stepList = '';
foreach ($steps as $step) {
    $stepList .= '<li>' . text($step) . '</li>';
}

return '<div class="row"><div class="col-12">'
    . '<h5>' . xlt('MedEx Onboarding') . '</h5>'
    . '<p>' . xlt('This onboarding module connects OpenEMR to your MedEx account, walks you through setup, and then installs the MedEx module.') . '</p>'
    . '<h6>' . xlt('What MedEx offers') . '</h6>'
    . '<p>' . xlt('The MedEx module brings your practice modern patient messaging:') . '</p>'
    . '<ul>' . $featureList . '</ul>'
    . '<h6>' . xlt('Install instructions') . '</h6>'
    . '<p class="text-muted">' . xlt('An internet connection to the MedEx servers is required: onboarding, account checks and the module download happen online in real time. There is no offline mode.') . '</p>'
    . '<ol>' . $stepList . '</ol>'
    . '<p><a class="btn btn-primary btn-sm" href="' . attr($webroot . '/interface/modules/custom_modules/oe-module-medex/public/index.php') . '" target="_blank">'
    . xlt('Open MedEx Onboarding')
    . '</a></p></div></div>';
