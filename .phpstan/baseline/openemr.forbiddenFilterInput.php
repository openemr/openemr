<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../admin.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../controllers/C_Document.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../controllers/C_Prescription.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../custom/ajax_download.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../gacl/admin/acl_test.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../index.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 12,
    'path' => __DIR__ . '/../../interface/billing/edih_main.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/billing/edit_payment.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 19,
    'path' => __DIR__ . '/../../interface/billing/new_payment.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/billing/print_daysheet_report_num1.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/billing/print_daysheet_report_num2.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/billing/print_daysheet_report_num3.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/billing/sl_eob_process.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/billing/ub04_helpers.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/admin.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 7,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/ajax_save.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 31,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/new.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 22,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/notegen.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 25,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/rx_print.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input_array\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/rx_print.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/save.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input_array\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/save.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/CAMOS/view.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/clinic_note/view.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/dictation/save.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 7,
    'path' => __DIR__ . '/../../interface/forms/fee_sheet/review/fee_sheet_ajax.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 6,
    'path' => __DIR__ . '/../../interface/forms/fee_sheet/review/fee_sheet_justify.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/gad7/save.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/note/print.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/note/save.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/note/view.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/painmap/view.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/phq9/save.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/prior_auth/C_FormPriorAuth.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/prior_auth/view.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../interface/forms/questionnaire_assessments/save.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input_array\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/questionnaire_assessments/save.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/requisition/new.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/reviewofs/save.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/ros/C_FormROS.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/ros/view.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/sdoh/save.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/soap/C_FormSOAP.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/soap/view.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/vitals/save.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/logview/logview.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 11,
    'path' => __DIR__ . '/../../interface/main/calendar/add_edit_event.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/main/messages/messages.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../interface/main/messages/save.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-ehi-exporter/public/index.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/library/faxMedia.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-weno/scripts/weno_pharmacy_search.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 78,
    'path' => __DIR__ . '/../../interface/new/new_comprehensive_save.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 8,
    'path' => __DIR__ . '/../../interface/patient_file/encounter/find_code_dynamic_ajax.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/patient_file/summary/disclosure_full.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/practice/ins_search.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input_array\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/practice/ins_search.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/reports/ippf_daily.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/smart/ehr-launch-client.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/super/edit_layout.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../interface/usergroup/email_send_test.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input_array\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/usergroup/email_send_test.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/usergroup/usergroup_admin.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input_array\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/usergroup/usergroup_admin.php',
];
$ignoreErrors[] = [
    'message' => '#^Call has\\(\\) on the Symfony Request input bag instead of filter_has_var\\(\\), which reads the raw input\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/ajax/execute_background_services.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/ajax/execute_background_services.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/ajax/prescription_drugname_lookup.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/ajax/upload.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 38,
    'path' => __DIR__ . '/../../library/edihistory/edih_io.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 10,
    'path' => __DIR__ . '/../../portal/add_edit_event_user.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../portal/lib/paylib.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 9,
    'path' => __DIR__ . '/../../sphere/process_response.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../src/ClinicalDecisionRules/Interface/Controller/ControllerAlerts.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Csrf/CsrfUtils.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Common/Http/RawPostParser.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
