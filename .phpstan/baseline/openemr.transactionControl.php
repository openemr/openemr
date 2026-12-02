<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^CompleteTrans\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/fee_sheet/review/fee_sheet_ajax.php',
];
$ignoreErrors[] = [
    'message' => '#^StartTrans\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/fee_sheet/review/fee_sheet_ajax.php',
];
$ignoreErrors[] = [
    'message' => '#^CompleteTrans\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/fee_sheet/review/fee_sheet_justify.php',
];
$ignoreErrors[] = [
    'message' => '#^StartTrans\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/fee_sheet/review/fee_sheet_justify.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:commitTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-ehi-exporter/src/Services/EhiExportJobService.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:rollbackTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-ehi-exporter/src/Services/EhiExportJobService.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:startTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-ehi-exporter/src/Services/EhiExportJobService.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:commitTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-ehi-exporter/src/Services/EhiExportJobTaskService.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:rollbackTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-ehi-exporter/src/Services/EhiExportJobTaskService.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:startTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-ehi-exporter/src/Services/EhiExportJobTaskService.php',
];
$ignoreErrors[] = [
    'message' => '#^begin_transaction\\(\\) controls the transaction behind the database layer\\. Use QueryUtils\\:\\:inTransaction\\(\\), so the transaction nests inside a caller\'s\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-weno/src/Services/DownloadWenoPharmacies.php',
];
$ignoreErrors[] = [
    'message' => '#^A LOCK TABLES statement sent as a query controls the transaction behind the database layer\\. Use QueryUtils\\:\\:inTransaction\\(\\), so the transaction nests inside a caller\'s\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/new/new_patient_save.php',
];
$ignoreErrors[] = [
    'message' => '#^A UNLOCK TABLES statement sent as a query controls the transaction behind the database layer\\. Use QueryUtils\\:\\:inTransaction\\(\\), so the transaction nests inside a caller\'s\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/new/new_patient_save.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:commitTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/history/history_sdoh_health_concerns.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:rollbackTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/history/history_sdoh_health_concerns.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:startTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/patient_file/history/history_sdoh_health_concerns.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:commitTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/classes/postmaster.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:rollbackTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/classes/postmaster.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:startTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/classes/postmaster.php',
];
$ignoreErrors[] = [
    'message' => '#^A LOCK TABLES statement sent as a query controls the transaction behind the database layer\\. Use QueryUtils\\:\\:inTransaction\\(\\), so the transaction nests inside a caller\'s\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/spreadsheet.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^A UNLOCK TABLES statement sent as a query controls the transaction behind the database layer\\. Use QueryUtils\\:\\:inTransaction\\(\\), so the transaction nests inside a caller\'s\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/spreadsheet.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:commitTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/sql.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:rollbackTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/sql.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:startTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/sql.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:commitTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Common/Uuid/UuidRegistry.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:rollbackTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Uuid/UuidRegistry.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:startTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Common/Uuid/UuidRegistry.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:commitTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Controllers/Interface/Forms/Observation/ObservationController.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:rollbackTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Controllers/Interface/Forms/Observation/ObservationController.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:startTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Controllers/Interface/Forms/Observation/ObservationController.php',
];
$ignoreErrors[] = [
    'message' => '#^BeginTrans\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 10,
    'path' => __DIR__ . '/../../src/Gacl/GaclApi.php',
];
$ignoreErrors[] = [
    'message' => '#^CommitTrans\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 12,
    'path' => __DIR__ . '/../../src/Gacl/GaclApi.php',
];
$ignoreErrors[] = [
    'message' => '#^RollbackTrans\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 32,
    'path' => __DIR__ . '/../../src/Gacl/GaclApi.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:commitTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/RestControllers/AuthorizationController.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:rollbackTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/RestControllers/AuthorizationController.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:startTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/RestControllers/AuthorizationController.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:commitTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/InsuranceService.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:rollbackTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/InsuranceService.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:startTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/InsuranceService.php',
];
$ignoreErrors[] = [
    'message' => '#^A SET TRANSACTION statement sent as a query controls the transaction behind the database layer\\. Use QueryUtils\\:\\:inTransaction\\(\\), so the transaction nests inside a caller\'s\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/TaskService.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:commitTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Services/Utils/SQLUpgradeService.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:rollbackTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Services/Utils/SQLUpgradeService.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:startTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Services/Utils/SQLUpgradeService.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:commitTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Telemetry/BackgroundTaskManager.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:rollbackTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Telemetry/BackgroundTaskManager.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:startTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Telemetry/BackgroundTaskManager.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:commitTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Telemetry/TelemetryRepository.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:rollbackTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Telemetry/TelemetryRepository.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:startTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Telemetry/TelemetryRepository.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:commitTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Telemetry/TelemetryService.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:rollbackTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Telemetry/TelemetryService.php',
];
$ignoreErrors[] = [
    'message' => '#^QueryUtils\\:\\:startTransaction\\(\\) starts or ends a transaction level by hand\\. Use QueryUtils\\:\\:inTransaction\\(\\), which also ends the level when an exception escapes\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Telemetry/TelemetryService.php',
];
$ignoreErrors[] = [
    'message' => '#^A LOCK TABLES statement sent as a query controls the transaction behind the database layer\\. Use QueryUtils\\:\\:inTransaction\\(\\), so the transaction nests inside a caller\'s\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Billing/X125010837PZipLogTest.php',
];
$ignoreErrors[] = [
    'message' => '#^A UNLOCK TABLES statement sent as a query controls the transaction behind the database layer\\. Use QueryUtils\\:\\:inTransaction\\(\\), so the transaction nests inside a caller\'s\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Billing/X125010837PZipLogTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
