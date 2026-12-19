<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated function collect_codetypes\\(\\)\\:
use CodeTypesService\\:\\:collectCodeTypes\\(\\)$#',
    'count' => 2,
    'path' => __DIR__ . '/../../custom/code_types.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated function collect_codetypes\\(\\)\\:
use CodeTypesService\\:\\:collectCodeTypes\\(\\)$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/billing/sl_receipts_report.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated function collect_codetypes\\(\\)\\:
use CodeTypesService\\:\\:collectCodeTypes\\(\\)$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/LBF/new.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated function collect_codetypes\\(\\)\\:
use CodeTypesService\\:\\:collectCodeTypes\\(\\)$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/a_issue.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated function collect_codetypes\\(\\)\\:
use CodeTypesService\\:\\:collectCodeTypes\\(\\)$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/view.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated function collect_codetypes\\(\\)\\:
use CodeTypesService\\:\\:collectCodeTypes\\(\\)$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/forms/procedure_order/common.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated function collect_codetypes\\(\\)\\:
use CodeTypesService\\:\\:collectCodeTypes\\(\\)$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/orders/types_edit.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated function oeFormatTime\\(\\)\\:
use DateFormatterUtils\\:\\:oeFormatTime\\(\\)$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/printed_fee_sheet.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated function collect_codetypes\\(\\)\\:
use CodeTypesService\\:\\:collectCodeTypes\\(\\)$#',
    'count' => 7,
    'path' => __DIR__ . '/../../interface/patient_file/summary/add_edit_issue.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated function oeFormatTime\\(\\)\\:
use DateFormatterUtils\\:\\:oeFormatTime\\(\\)$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/patient_tracker/patient_tracker.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated function oeFormatTime\\(\\)\\:
use DateFormatterUtils\\:\\:oeFormatTime\\(\\)$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/reports/appointments_report.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated function collect_codetypes\\(\\)\\:
use CodeTypesService\\:\\:collectCodeTypes\\(\\)$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/reports/clinical_reports.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated function oeFormatTime\\(\\)\\:
use DateFormatterUtils\\:\\:oeFormatTime\\(\\)$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/reports/patient_flow_board_report.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated function collect_codetypes\\(\\)\\:
use CodeTypesService\\:\\:collectCodeTypes\\(\\)$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/reports/receipts_by_method_report.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated function get_db\\(\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/ORDataObject/ORDataObject.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
