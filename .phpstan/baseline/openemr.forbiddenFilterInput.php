<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../admin.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../controllers/C_Document.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../controllers/C_Prescription.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../custom/ajax_download.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../gacl/admin/acl_test.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/logview/logview.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 10,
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
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-weno/scripts/weno_pharmacy_search.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 2,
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
    'count' => 8,
    'path' => __DIR__ . '/../../portal/add_edit_event_user.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../portal/lib/paylib.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../sphere/process_response.php',
];
$ignoreErrors[] = [
    'message' => '#^Read the Symfony Request input bags instead of filter_input\\(\\), which signals errors by returning false or null\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../src/ClinicalDecisionRules/Interface/Controller/ControllerAlerts.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
