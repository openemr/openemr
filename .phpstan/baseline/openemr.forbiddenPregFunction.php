<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../contrib/util/repair_questionnaire_json.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../controllers/C_Document.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../controllers/C_Document.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../controllers/C_Prescription.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../controllers/C_Prescription.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../custom/BillingExport.csv.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../custom/export_labworks.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/batchcom/batchEmail.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/batchcom/batchcom.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/billing/get_claim_file.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../interface/billing/sl_eob_invoice.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/billing/sl_eob_process.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 14,
    'path' => __DIR__ . '/../../interface/code_systems/list_staged.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/eRxStore.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/eRx_xml.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 8,
    'path' => __DIR__ . '/../../interface/eRx_xml.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/fax/fax_dispatch.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/fax/faxq.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/admin.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/admin.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/ajax_save.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/content_parser.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/content_parser.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 7,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/content_parser.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/new.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/new.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/new.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/notegen.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/notegen.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/rx_print.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/SpectacleRx.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 9,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/SpectacleRx.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/SpectacleRx.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/drawing_background.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 11,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/php/clinical_helpers.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/php/drawing_backgrounds.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 10,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/php/drawing_backgrounds.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 8,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/php/eye_mag_functions.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 31,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/php/eye_mag_functions.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/php/taskman_functions.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/report.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/save.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/view.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/forms/procedure_order/common.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/forms/vitals/C_FormVitals.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/vitals/C_FormVitals.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/vitals/report.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../interface/forms_admin/forms_admin.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/globals.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/logview/erx_logview.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../interface/logview/logview.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/main/calendar/find_appt_popup.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/main/calendar/includes/pnAPI.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replaceCallback\\(\\) instead of preg_replace_callback\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/main/calendar/includes/pnAPI.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../interface/main/calendar/includes/pnAPI.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/main/calendar/includes/pnMod.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/main/calendar/modules/PostCalendar/common.api.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/main/calendar/modules/PostCalendar/common.api.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/main/calendar/modules/PostCalendar/pnincludes/Date/Calc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/main/calendar/modules/PostCalendar/pnuserapi.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/main/dated_reminders/dated_reminders_add.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/main/finder/patient_select.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/main/ippf_export.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/main/ippf_export.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/main/messages/messages.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-dashboard-context/ModuleManagerListener.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-dashboard-context/src/Services/DashboardContextAdminService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-dashboard-context/src/Services/DashboardContextService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-dashboard-context/src/Services/ModuleService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/library/faxMedia.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/BootstrapService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/Controller/AppDispatch.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/Controller/AppDispatch.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/Controller/EtherFaxActions.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/Controller/FaxDocumentService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/Controller/RCFaxClient.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/Controller/RCFaxClient.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/Controller/SignalWireClient.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/RestClient/SignalWire/Rest/Client.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/Service/FaxUploadStaging.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/Utils/SignalWireWebhookValidator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-medex/public/index.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-medex/src/Installer.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-medex/src/PracticeProfile.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-weno/ModuleManagerListener.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-weno/src/Services/DownloadWenoPharmacies.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replaceCallback\\(\\) instead of preg_replace_callback\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-weno/src/Services/DownloadWenoPharmacies.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-weno/src/Services/DownloadWenoPharmacies.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-weno/src/Services/ModuleService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-weno/src/Services/TransmitProperties.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-weno/src/Services/WenoLogService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-weno/src/Services/WenoValidate.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Application/src/Application/Model/ApplicationTable.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Application/src/Application/Model/ApplicationTable.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Application/src/Application/Plugin/CommonPlugin.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Controller/EncountermanagerController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Controller/MapperController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Controller/SetupController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Controller/SetupController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 15,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Model/CarecoordinationTable.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Model/CcdTable.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Model/EncounterccdadispatchTable.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 10,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Model/EncounterccdadispatchTable.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Model/EncounterccdadispatchTable.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Ccr/src/Ccr/Controller/CcrController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Ccr/src/Ccr/Model/CcrTable.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Documents/src/Documents/Plugin/Documents.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Immunization/src/Immunization/Controller/ImmunizationController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Immunization/src/Immunization/Controller/ImmunizationController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Installer/src/Installer/Controller/InstallerController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Installer/src/Installer/Controller/InstallerController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Installer/src/Installer/Model/InstModuleTable.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Installer/src/Installer/Model/InstModuleTable.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/PrescriptionTemplates/src/PrescriptionTemplates/Controller/PrescriptionTemplatesController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Syndromicsurveillance/src/Syndromicsurveillance/Model/SyndromicsurveillanceTable.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/orders/patient_match_dialog.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/orders/receive_hl7_results.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../interface/orders/receive_hl7_results.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 9,
    'path' => __DIR__ . '/../../interface/patient_file/download_template.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/encounter/diagnosis.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/patient_file/encounter/find_code_history.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/front_payment.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/front_payment.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/history/edit_billnote.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/letter.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/patient_file/pos_checkout_ippf.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/patient_file/pos_checkout_normal.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/problem_encounter.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:grep\\(\\) instead of preg_grep\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/report/custom_report.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../interface/patient_file/report/custom_report.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/summary/demographics.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/patient_file/summary/demographics.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/summary/pnotes.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/patient_file/summary/pnotes_full.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/patient_file/summary/pnotes_full.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/summary/pnotes_full_add.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/summary/pnotes_full_add.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/patient_file/summary/shot_record.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/transaction/print_referral.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/practice/ins_list.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/reports/audit_log_tamper_report.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/reports/front_receipts_report.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 11,
    'path' => __DIR__ . '/../../interface/reports/ippf_statistics.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/super/edit_globals.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/super/edit_layout_props.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../interface/super/edit_list.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/super/edit_list.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/therapy_groups/therapy_groups_views/appointmentComponent.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/FeeSheet.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/MedEx/API.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/MedEx/API.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 9,
    'path' => __DIR__ . '/../../library/MedEx/API.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/MedEx/API.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/ajax/upload.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/api.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/appointments.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/classes/Controller.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../library/classes/Document.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/classes/Installer.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/classes/Prescription.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/classes/fpdf/fpdf.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../library/classes/fpdf/fpdf.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../library/classes/smtp/smtp.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/classes/thumbnail/ThumbnailGenerator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/custom_template/ajax_code.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/dated_reminder_functions.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/edihistory/edih_archive.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../library/edihistory/edih_csv_data.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/edihistory/edih_csv_data.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../library/edihistory/edih_csv_inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/edihistory/edih_csv_inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/edihistory/edih_csv_inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/edihistory/edih_uploads.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/edihistory/edih_uploads.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/formatting.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/formatting.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/formdata.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/formdata.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/global_functions.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../library/global_functions.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../library/global_functions.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/htmlspecialchars.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/maviq_phone_api.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/options.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 16,
    'path' => __DIR__ . '/../../library/options.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../library/patient.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../library/patient.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/pnotes.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/sanitize.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/sanitize.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/sanitize.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/translation.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/xmltoarray_parser_htmlfix.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../portal/add_edit_event_user.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../portal/find_appt_popup_user.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../portal/get_patient_documents.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../portal/import_template.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../portal/lib/appsql.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../portal/lib/appsql.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../portal/portal_payment.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:grep\\(\\) instead of preg_grep\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../portal/report/portal_custom_report.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../portal/report/portal_custom_report.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../setup.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../setup.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../sites/default/LBF/LBFgcac.plugin.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../sites/default/statement.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../sql_patch.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../sql_upgrade.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Appointment/Arrival/ArrivalAppointmentPicker.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Appointment/Reschedule/AppointmentChange.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Appointment/Reschedule/CalendarSlot.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Appointment/Reschedule/LegacyRescheduleStore.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Appointment/Reschedule/LegacyScheduleCheck.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Appointment/Reschedule/RescheduleEndpoint.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Appointment/VisitList/VisitListPostedBlock.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/BC/FallbackRouter.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/BillingUtilities.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 21,
    'path' => __DIR__ . '/../../src/Billing/Claim.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../src/Billing/Claim.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/Claim.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/CollectionsReportSelection.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/EDI270.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/EDI270.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/EDI270.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/EdiHistory/EdiFormat.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/EdiHistory/X12File.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/EdiHistory/X12File.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/EraFilenameValidator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/EraPosting/ClaimPayment.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/EraPosting/ClaimPosting.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Billing/Hcfa1500.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Billing/Hcfa1500.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/HcpcsDrugDefaults.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Billing/Invoice/InvoiceSearchCriteria.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/ParseERA.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/SLEOB.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Billing/Statement/StatementFileOutput.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/Billing/X125010837I.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/X125010837I.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/Billing/X125010837P.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Billing/X125010837P.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/X12Receive/SiteReceivedFileStore.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/Cda/InternalToCdaConverter.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Cda/InternalToCdaConverter.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/ClinicalDecisionRules/Interface/Controller/ControllerAjax.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../src/Common/Auth/AuthHash.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/Common/Auth/AuthUtils.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Auth/OpenIDConnect/ClientScopeEditPolicy.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Auth/OpenIDConnect/Entities/ClientEntity.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Common/Auth/OpenIDConnect/Entities/ScopeEntity.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Auth/OpenIDConnect/Entities/ScopeEntity.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Calendar/RepeatAdvance.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Command/CqmCalculateCommand.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Command/GeneratePhpstanTypesCommand.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 8,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/BranchCutReleaseTargetsMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/BranchCutReleaseTargetsMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/BranchCutReleaseTargetsMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replaceCallback\\(\\) instead of preg_replace_callback\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/DockerComposeProductionMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 6,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/DockerUpgradeScaffoldMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/DockerUpgradeScaffoldMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/DockerfileOpenemrVersionMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/DockerfileOpenemrVersionMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 7,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/PatchPrepReleaseTargetsMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/PatchPrepReleaseTargetsMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/PatchPrepReleaseTargetsMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 11,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/PostReleaseTargetsMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/PostReleaseTargetsMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/PostReleaseTargetsMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/SqlUpgradeSkeletonMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/Mutator/SqlUpgradeSkeletonMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Common/Command/ReleasePrep/MutatorContext.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Database/LayoutColumnUpdate.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Database/QueryUtils.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/DirectMessaging/DirectReplyHeaders.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/DirectMessaging/DirectReplyHeaders.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Filesystem/SafeIncludeResolver.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Http/HttpRestParsedRoute.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Http/HttpRestParsedRoute.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Logging/EventAuditLogger.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Session/PortalSessionPidGuard.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Session/Storage/ReadAndCloseNativeSessionStorage.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Utils/PaginationUtils.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../src/Common/Utils/RandomGenUtils.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Utils/StringUtils.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/Common/Utils/ValidationUtils.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Uuid/UuidRegistry.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Common/Zip/DicomZip.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/Controllers/Interface/Super/QuestionnaireAvailabilityController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Controllers/Interface/Task/TaskListController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replaceCallback\\(\\) instead of preg_replace_callback\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Controllers/Portal/Patient/PortalPatientController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Core/AbstractModuleActionListener.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Core/Header.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Core/InfoTxt.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Engine/Evaluator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Engine/IntervalLists.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Engine/IntervalLists.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Engine/MeasureCalculator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Qdm/JsDate.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Qdm/QdmObject.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Qdm/QdmPatient.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Qdm/QdmPatient.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Types/Comparison.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Types/CqlDate.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Types/CqlDateTime.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Types/Quantity.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Ucum/UcumUnit.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Ucum/UnitStringParser.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Ucum/UnitStringParser.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Util/JavaScript.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replaceCallback\\(\\) instead of preg_replace_callback\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Util/JavaScript.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Util/JavaScript.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Util/Units.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Util/Units.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Generator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/Cqm/QrdaControllers/QrdaReportController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/DemoSeed/Import/ImportedPatient.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/DemoSeed/Plan/EmailPool.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/DemoSeed/Plan/PhoneNumberPool.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/DemoSeed/SeedFile/AgeRange.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/DemoSeed/SeedFile/ContactDataSettings.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/DemoSeed/SeedFile/DayOffsets.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/DemoSeed/SeedFile/DayRange.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/DemoSeed/SeedFile/FacilitySpec.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/DemoSeed/SeedFile/Npi.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/DemoSeed/SeedFile/NumberFormat.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/DemoSeed/SeedFile/NumberFormat.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/DemoSeed/SeedFile/ProviderSpec.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/DemoSeed/SeedFile/TimeWindow.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/DemoSeed/SeedFile/VisitListRule.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Documents/DocumentStoragePath.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Encryption/Message.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../src/FHIR/SMART/SMARTLaunchToken.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Forms/EyeMag/BaseDrawing.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Forms/EyeMag/EyeFormData.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Forms/EyeMag/FamilyHistory.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Forms/EyeMag/ReportRenderer.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replaceCallback\\(\\) instead of preg_replace_callback\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Forms/EyeMag/ReportRenderer.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Forms/EyeMag/ReportRenderer.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Forms/EyeMag/ReportRenderer.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Forms/PhysicalExam/DiagnosisHelper.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../src/PatientFile/Deletion/DeletionRequest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Pdf/PatientPortalPDFDocumentCreator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replaceCallback\\(\\) instead of preg_replace_callback\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/Pdf/PatientPortalPDFDocumentCreator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Pdf/PatientPortalPDFDocumentCreator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Pdf/SameOriginUriFilter.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Portal/Routing/PortalRouter.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/PostCalendar/ViewModel/CalendarHoverCard.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/PostCalendar/ViewModel/CalendarHoverDetails.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../src/PostCalendar/ViewModel/CalendarRenderDataBuilder.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/PostCalendar/ViewModel/CalendarViewModel.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/RestControllers/Authorization/BearerTokenAuthorizationStrategy.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/RestControllers/Config/RestConfig.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/RestControllers/FHIR/FhirGenericRestController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/RestControllers/FHIR/FhirPatientAppWriteController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/RestControllers/FHIR/FhirTaskRestController.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/RestControllers/RestControllerHelper.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/RestControllers/SMART/ScopePermissionParser.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/RestControllers/Subscriber/SiteSetupListener.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Rx/Ensora/ErxXmlBuilder.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Rx/RxList.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Services/Background/SymfonyBackgroundServiceSpawner.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Background/SymfonyBackgroundServiceSpawner.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/BaseService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/CarePlanService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/CareTeamService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Services/Cda/CdaTemplateImportDispose.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../src/Services/Cda/CdaTemplateParse.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../src/Services/Cda/CdaTemplateParse.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Services/Cda/CdaTextParser.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Cda/ClinicalNoteParser.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replaceCallback\\(\\) instead of preg_replace_callback\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Cda/Schematron/DocumentPredicateRewriter.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Cda/Schematron/VocabularyExtractor.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replaceCallback\\(\\) instead of preg_replace_callback\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Cda/Schematron/XPathVariableExpander.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Services/CodeTypes/Search/CodeSearchQueryBuilder.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/DemographicsRelatedPersonsService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 19,
    'path' => __DIR__ . '/../../src/Services/DocumentTemplates/DocumentTemplateRender.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Services/Email/Smtp/MicrosoftOAuthSettings.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/FhirCarePlanService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/FhirCareTeamService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/FhirCareTeamService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/FhirDateTimeParser.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Services/FHIR/FhirPatientService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/FhirPatientService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/FhirTaskWriteRules.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/FhirValidationService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/Import/FhirBundleImporter.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/Import/FhirBundleImporter.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/QuestionnaireResponse/FhirQuestionnaireResponseFormService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/ServiceRequest/FhirServiceRequestReferralService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Services/FacilityService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Forms/CarePlanFormService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Insurance/EffectiveInsuranceRule.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/InsuranceCompanyService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Patient/PatientActiveStatus.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientAdvanceDirectiveService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientFinder/PatientFinderAppointments.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientFinder/PatientFinderColumn.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientFinder/PatientFinderDetailService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientFinder/PatientFinderQueryBuilder.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Services/PatientFinder/PatientFinderQueryBuilder.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientFinder/PatientFinderSearchMode.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientFlags/FlagDefinitionDraft.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientReview/EventAuditReviewTrail.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientReview/FhirResourceType.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientReview/FhirWrite/PatientWriteContext.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/Services/PatientReview/FhirWrite/PatientWriteFields.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientReview/FhirWrite/PatientWriteProvenance.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientReview/FhirWrite/PatientWriteSummary.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientReview/FhirWrite/QuestionnaireResponseWriteApplier.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientReview/Migration/LegacyActivityMapping.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Services/PatientReview/PaymentCardDetector.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientReview/PaymentCardDetector.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientReview/Portal/PortalPaymentAmount.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientReview/Portal/SessionReviewActor.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientReview/ReviewRequestMapper.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PatientService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PhoneNumberService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replaceCallback\\(\\) instead of preg_replace_callback\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PortalProfile/PortalProfileService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/PrescriptionService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Qdm/Services/ReferralOrderService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Qrda/QrdaReportService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Questionnaire/Import/LoincFormClient.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Questionnaire/Import/QuestionnaireImportService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Questionnaire/QuestionnaireAvailabilityLookups.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Questionnaire/QuestionnaireAvailabilityService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/ReferralTaskService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/SDOH/HistorySdohService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/SDOH/HistorySdohService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Search/DateSearchField.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Search/FhirSearchValueEscape.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Search/SearchFieldStatementResolver.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Storage/CacheDirectory.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/UserTaxonomyService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Utils/DateFormatterUtils.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 22,
    'path' => __DIR__ . '/../../src/Services/Utils/SQLUpgradeService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Utils/SQLUpgradeService.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Tabs/DefaultTabsFilter.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Task/TaskAutomation.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Task/TaskRepository.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Task/TaskRepository.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Telemetry/GeoTelemetry.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/USPS/USPSAddressVerifyV3.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Acceptance/Install/InstallWizardUiTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Acceptance/Install/InstallWizardUiTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Acceptance/Install/InstallWizardUiTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Acceptance/Support/AcceptanceContext.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Acceptance/Support/OAuth2/AuthCodeFlow.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Acceptance/Support/PantherAcceptanceTestCase.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Acceptance/Ui/AppointmentPersistenceAcceptanceTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Acceptance/Ui/BbCreateStaffAcceptanceTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Acceptance/Ui/DdOpenPatientAcceptanceTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Acceptance/Ui/DocumentPersistenceAcceptanceTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Acceptance/Ui/FfOpenEncounterAcceptanceTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Acceptance/Ui/KkEncounterFormNavbarUrlAcceptanceTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Acceptance/Version/VersionDisplayAcceptanceTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/PHPStan/Rules/ForbiddenCoversRule.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/PHPStan/Rules/ForbiddenCurlFunctionsRule.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/PHPStan/Rules/Sql/ReservedWordRegistry.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/PHPStan/Rules/Sql/SqlReservedWordRule.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Api/AddressBookClientAdminTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Api/DocumentApiTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Api/UserSettingsGlobalPrefixGuardTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Certification/HIT1/G9_Certification/CCDADocRefGenerationTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/E2e/BbCreateStaffTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Fixtures/BaseFixtureManager.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Billing/EraAdjustmentMemoTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replaceCallback\\(\\) instead of preg_replace_callback\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Billing/EraAutoPost/RemittanceReaderTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Billing/EraAutoPost/RemittanceReaderTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Billing/FeeSheetReopenDefaultTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Cda/InternalToCdaConverterTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Cda/InternalToCdaConverterTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Cda/Schematron/SchematronValidatorTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Common/Acl/LegacyEndpointPermissionOrderIsolatedTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Common/Auth/OpenIDConnect/Grant/ClientGrantTypeEnforcementWiringIsolatedTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Common/Command/BackgroundServicesCommandTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Common/DirectMessaging/PhiMailReceiverBackgroundServiceTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Common/Twig/TwigInlineStyleTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Common/Utils/PaginationUtilsTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Core/AssetCacheBusterTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Core/AssetCacheBusterTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replaceCallback\\(\\) instead of preg_replace_callback\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Core/AssetCacheBusterTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Cqm/Cql/IntervalGoldenTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Cqm/Cql/TemporalGoldenTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Cqm/Cql/UnitsGoldenTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Forms/EyeMag/NewFormRedirectUrlTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Forms/EyeMag/ReportRendererTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Forms/ReasonCodeWidgetWebRootTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Immunization/ImmunizationSqlInjectionFixTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Modules/EhiExporter/EhiExporterEraPostingTablesTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Modules/EhiExporter/EhiExporterEraPostingTablesTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Modules/EhiExporter/EhiExporterPatientFlagTablesTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Modules/EhiExporter/EhiExporterPatientFlagTablesTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Modules/EhiExporter/EhiExporterPatientStatementsTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Modules/EhiExporter/EhiExporterPatientStatementsTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 7,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Modules/ModuleSqlIdempotencyTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/PHPStan/FatalBaselineCapsIsolatedTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/PHPStan/FatalBaselineCapsIsolatedTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Reports/SuperbillDateRangeTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/RestControllers/PrescriptionRestControllerAclIsolatedTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/RestRoutes/AllergyConditionRouteParameterTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/RestRoutes/FhirRouteAclEnforcementIsolatedTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/RestRoutes/PrescriptionRouteAclEnforcementIsolatedTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Services/Email/Smtp/MyMailerSmtpSignInTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Services/Email/Smtp/MyMailerSmtpSignInTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Services/Lists/ListItemAddPolicyTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Services/Lists/ListItemAddPolicyTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Services/PatientReview/FhirWrite/PatientWritePolicyIsolatedTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Services/Questionnaire/QuestionnaireAvailabilityIsolatedTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Services/Questionnaire/QuestionnaireAvailabilityIsolatedTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Services/ReferralDisplayTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Validators/BaseValidatorTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Validators/CoverageValidatorTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Validators/PatientValidatorTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/library/EdihArchiveNamePatternTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Calendar/RepeatSeriesWalkTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../tests/Tests/Services/Common/Layouts/FieldRenderingSnapshotTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/FHIR/QuestionnaireResponse/FhirQuestionnaireResponseFormServiceUnitTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Forms/PhysicalExam/EditDiagnosesTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../tests/Tests/Services/Modules/Carecoordination/Model/CcdaGeneratorTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Modules/Carecoordination/Model/CcdaGeneratorTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/PatientFinderCriteriaDatabaseTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Qdm/ReferralLoopServicesDatabaseTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../tests/Tests/SmartLaunch/SmartLaunchQuestionnaireTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Support/Fixtures/UuidRegistryCleanup.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Unit/Services/Questionnaire/QuestionnaireAvailabilityServiceTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/AclAdministrationPermissionTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/AclAdministrationPermissionTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:matchAll\\(\\) instead of preg_match_all\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/ClinicNotePatientScopeTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/ClinicNotePatientScopeTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 7,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/DashboardFragmentPermissionTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/EncounterListIssueTitleTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/InsuranceEditPolicyTypesTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/IssueFormAccessTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/LegacyEndpointPermissionTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/PortalDocumentLibraryPermissionTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/PortalPatientApiContractTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/ReferralResendEndpointTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/WebLoginTotpFlowTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/ZendModulePermissionTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/event-catalog/src/CatalogVisitor.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tools/event-catalog/src/CatalogVisitor.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/event-catalog/src/CatalogVisitor.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/event-catalog/src/EventCatalog.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/event-catalog/src/EventCatalogExtractor.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tools/event-catalog/src/MarkdownCatalogRenderer.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../tools/event-catalog/src/MarkdownCatalogRenderer.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tools/release/bin/capture-changelog-fixture.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/release/bin/check-vendored.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tools/release/bin/extract-changelog-section.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/release/bin/package-assemble.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../tools/release/src/BinaryForgePin.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/release/src/BinaryForgePinReader.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/release/src/BinaryForgeResolver.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../tools/release/src/BranchVersionResolver.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/release/src/BranchVersionResolver.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 7,
    'path' => __DIR__ . '/../../tools/release/src/ChangelogGenerator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/release/src/CompatibilityNotesRenderer.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../tools/release/src/Mutator/ChangelogMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replaceCallback\\(\\) instead of preg_replace_callback\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/release/src/Mutator/ChangelogMutator.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../tools/release/src/TagCreationRequest.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/release/src/TagDispatchPayload.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/release/src/TagVerifier.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:split\\(\\) instead of preg_split\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/release/src/TagVerifier.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:match\\(\\) instead of preg_match\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/release/src/VendoredFileChecker.php',
];
$ignoreErrors[] = [
    'message' => '#^Use Composer\\\\Pcre\\\\Preg\\:\\:replace\\(\\) instead of preg_replace\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tools/release/src/VendoredFileChecker.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
