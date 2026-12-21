<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Strict comparison using \\=\\=\\= between 1 and 1 will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/billing/print_billing_report.php',
];
$ignoreErrors[] = [
    'message' => '#^Strict comparison using \\=\\=\\= between 1 and 1 will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/billing/print_daysheet_report_num2.php',
];
$ignoreErrors[] = [
    'message' => '#^Strict comparison using \\=\\=\\= between 1 and 1 will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/billing/print_daysheet_report_num3.php',
];
$ignoreErrors[] = [
    'message' => '#^Strict comparison using \\=\\=\\= between 1 and 1 will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/clinic_note/report.php',
];
$ignoreErrors[] = [
    'message' => '#^Strict comparison using \\=\\=\\= between 1 and 1 will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/soap/report.php',
];
$ignoreErrors[] = [
    'message' => '#^Strict comparison using \\=\\=\\= between \'\\-patient\\-\' and \'\\-patient\\-\' will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/main/messages/messages.php',
];
$ignoreErrors[] = [
    'message' => '#^Strict comparison using \\=\\=\\= between \'child\' and \'child\' will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-ehi-exporter/src/Services/EhiExporter.php',
];
$ignoreErrors[] = [
    'message' => '#^Strict comparison using \\=\\=\\= between 0 and 0 will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Application/ajax/reporting_period_handler.php',
];
$ignoreErrors[] = [
    'message' => '#^Strict comparison using \\=\\=\\= between \'true\' and \'true\' will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Immunization/src/Immunization/Controller/ImmunizationController.php',
];
$ignoreErrors[] = [
    'message' => '#^Strict comparison using \\=\\=\\= between \'pid\' and \'pid\' will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/encounter/forms.php',
];
$ignoreErrors[] = [
    'message' => '#^Strict comparison using \\=\\=\\= between \'\' and \'\' will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/reports/audit_log_tamper_report.php',
];
$ignoreErrors[] = [
    'message' => '#^Strict comparison using \\=\\=\\= between \'\' and \'\' will always evaluate to true\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../library/clinical_rules.php',
];
$ignoreErrors[] = [
    'message' => '#^Strict comparison using \\=\\=\\= between \'object\' and \'object\' will always evaluate to true\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Menu/MenuItems.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
