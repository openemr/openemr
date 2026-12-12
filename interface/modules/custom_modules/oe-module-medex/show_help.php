<?php

/**
 * MedEx Onboarding - Module Manager help dialog.
 *
 * Included by ModuleManagerListener::help_requested(); returns the help HTML
 * as a string so the listener can show it. Styled with the MedEx UI tokens
 * (same palette as the onboarding page) without loading its remote stylesheet
 * into the admin page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Core\OEGlobalsBag;

$webroot = OEGlobalsBag::getInstance()->getWebRoot();

// The onboarding page only loads while the module is enabled; after Unregister
// the link would land on an access-denied page, so say what to do first instead.
$moduleRows = \OpenEMR\Common\Database\QueryUtils::fetchRecords(
    "SELECT `mod_active` FROM `modules` WHERE `mod_directory` = ? LIMIT 1",
    ['oe-module-medex']
);
$activeRaw = $moduleRows[0]['mod_active'] ?? 0;
$moduleEnabled = is_numeric($activeRaw) && (int) $activeRaw === 1;

$features = [
    xl('Reminders by SMS, WhatsApp, phone and email'),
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
    $featureList .= '<li><i class="fa fa-check mx-help-check" aria-hidden="true"></i> ' . text($feature) . '</li>';
}

$steps = [
    xl('OpenEMR 8.6 or later is required. Install and enable this module in Modules > Manage Modules (administrators only); onboarding opens automatically.'),
    xl('Connect an existing MedEx account or create one. Practices that used MedEx before this OpenEMR upgrade are connected automatically. On a current MedEx customer, try this on a shadow server first.'),
    xl('Finish onboarding: practice details, providers, agreements and activation.'),
    xl('Click Install MedEx. The package is verified against MedEx\'s release signature before it is installed. Then log out and back in to see MedEx in your menus.'),
];
$stepList = '';
$n = 0;
foreach ($steps as $step) {
    $n++;
    $stepList .= '<li><b class="mx-help-step">' . $n . '</b> ' . text($step) . '</li>';
}

return '<style>'
    . '#mx-help{--mx-primary:#153a63;--mx-accent:#2f80ed;--mx-line:#d7dee8;--mx-muted:#5b6b7c;font-size:14px;color:#1f2933}'
    . '#mx-help .mx-help-head{background:linear-gradient(135deg,#153a63,#24507f);color:#fff;border-radius:10px 10px 0 0;padding:14px 18px}'
    . '#mx-help .mx-help-head h5{margin:0;font-size:17px;font-weight:600;letter-spacing:.2px}'
    . '#mx-help .mx-help-head p{margin:2px 0 0;font-size:12.5px;opacity:.85}'
    . '#mx-help .mx-help-body{background:#fff;border:1px solid var(--mx-line);border-top:0;border-radius:0 0 10px 10px;padding:16px 18px}'
    . '#mx-help h6{margin:14px 0 6px;color:var(--mx-primary);font-size:13px;font-weight:700;text-transform:uppercase;letter-spacing:.4px}'
    . '#mx-help h6:first-of-type{margin-top:4px}'
    . '#mx-help ul,#mx-help ol{margin:0 0 6px;padding-left:4px;list-style:none}'
    . '#mx-help .mx-help-features{column-count:2;column-gap:24px}'
    . '#mx-help .mx-help-features li{break-inside:avoid;margin:4px 0}'
    . '#mx-help li{margin:5px 0;line-height:1.4}'
    . '#mx-help .mx-help-check{color:#1e7e34;margin-right:6px}'
    . '#mx-help .mx-help-step{display:inline-flex;width:20px;height:20px;margin-right:6px;align-items:center;justify-content:center;border-radius:50%;background:var(--mx-accent);color:#fff;font-size:11px}'
    . '#mx-help .mx-help-note{background:#dcebfa;border:1px solid var(--mx-line);border-radius:8px;padding:9px 12px;font-size:12.5px;color:#33475b;margin:8px 0 12px}'
    . '#mx-help .mx-help-btn{display:inline-block;background:var(--mx-accent);color:#fff;border-radius:8px;padding:8px 16px;font-weight:600;font-size:13px;text-decoration:none}'
    . '#mx-help .mx-help-btn:hover{filter:brightness(.95);color:#fff;text-decoration:none}'
    . '</style>'
    . '<div id="mx-help">'
    . '<div class="mx-help-head"><h5>' . xlt('MedEx Onboarding') . '</h5>'
    . '<p>' . xlt('Connect your MedEx account, finish setup, then install MedEx.') . '</p></div>'
    . '<div class="mx-help-body">'
    . '<h6>' . xlt('What MedEx offers') . '</h6>'

    . '<ul class="mx-help-features">' . $featureList . '</ul>'
    . '<h6>' . xlt('Pricing') . '</h6>'
    . '<ul class="mx-help-features">'
    . '<li>' . text(xl('1 provider: $19.95 per month')) . '</li>'
    . '<li>' . text(xl('2-5 providers: $39.90 per month')) . '</li>'
    . '<li>' . text(xl('Each provider above 5: +$9.95 per month')) . '</li>'
    . '<li>' . text(xl('WhatsApp reminders (optional, opt-in): $19.95 per month plus Meta\'s $10 per month surcharge and message usage')) . '</li>'
    . '<li>' . text(xl('Other add-ons (e.g. dedicated number) are priced separately')) . '</li>'
    . '</ul>'
    . '<p class="text-muted" style="font-size:12px;margin:2px 0 6px">' . xlt('Prices in US dollars per month. Onboarding confirms current pricing for your practice and provider count.') . '</p>'
    . '<h6>' . xlt('Install instructions') . '</h6>'
    . '<div class="mx-help-note"><i class="fa fa-wifi" aria-hidden="true"></i> '
    . xlt('An internet connection to the MedEx servers is required: onboarding, account checks and the module download happen online in real time. There is no offline mode.') . '</div>'
    . '<ol>' . $stepList . '</ol>'
    . ($moduleEnabled
        ? '<p style="margin:12px 0 2px"><a class="mx-help-btn" href="' . attr($webroot . '/interface/modules/custom_modules/oe-module-medex/public/index.php') . '" target="_blank">'
            . xlt('Open MedEx Onboarding') . '</a></p>'
        : '<p class="text-muted" style="margin:12px 0 2px"><i class="fa fa-info-circle" aria-hidden="true"></i> '
            . xlt('Install and enable the module first; onboarding then opens automatically (or use the gear icon).') . '</p>')
    . '</div></div>';
