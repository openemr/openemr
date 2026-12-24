<?php

/**
 * EHI Exporter module page: lists export tasks and starts or polls an export.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2023 OpenEMR Foundation, Inc
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\EhiExporter;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputInt;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

require_once(__DIR__ . "/../../../../globals.php");

/**
 * @global OpenEMR\Core\ModulesClassLoader $classLoader
 */
$bootstrap = Bootstrap::instantiate(OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher(), OEGlobalsBag::getInstance()->getKernel());
$exporter = $bootstrap->getExporter();


if (!AclMain::aclCheckCore("admin", "super")) {
    $twig = $bootstrap->getTwig();
    echo $twig->render("error/400.html.twig", ['statusCode' => 401, 'errorMessage' => 'Access Denied']);
    exit;
}

$result = null;
$includeDocuments = false;
$defaultZipSize = 500; // size in MB
$memoryLimitUpdated = false;
$errorMessage = "";
$twig = $bootstrap->getTwig();
if (isset($_POST['submit'])) {
    try {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        if (!CsrfUtils::verifyCsrfToken($_POST['_token'] ?? '', session: $session)) {
            throw new \InvalidArgumentException(xl("Invalid CSRF token"));
        }
        $memoryLimitUpdated = ini_set("memory_limit", "-1"); // set the memory limit to be unlimited so we can run the export.
        $pid = intval($_POST['pid'] ?? 0);
        $includeDocuments = intval($_POST['include_documents'] ?? 0) === 1;
        $fileSizeLimit = intval($_POST['file_size_limit'] ?? 500);
        if ($_POST['action'] == 'createExport') {
            if ($pid > 0) {
                $job = $exporter->createExportPatientJob($pid, $includeDocuments, $fileSizeLimit);
//                $result = $exporter->exportPatient($pid, $includeDocuments, $fileSizeLimit);
            } else {
                $job = $exporter->createExportPatientPopulationJob($includeDocuments, $fileSizeLimit);
//                $result = $exporter->exportAll($includeDocuments, $fileSizeLimit);
            }
            echo $twig->render(
                Bootstrap::MODULE_NAME . DIRECTORY_SEPARATOR . 'ehi-exporter-tasks.html.twig',
                [
                    'result' => $result
                    ,'job' => $job
                    , 'assetPath' => $bootstrap->getAssetPath()
                    ,'postUrl' => OEGlobalsBag::getInstance()->getWebRoot() . Bootstrap::MODULE_INSTALLATION_PATH . '/'
                                    . Bootstrap::MODULE_NAME . '/public/index.php'
                ]
            );
        // TODO: @adunsulag we really should move all of this into a controller to be cleaner, but we are time crunched here.
        } elseif ($_POST['action'] == 'startExport') {
            $taskId = InputInt::of(CurrentRequest::get()->request, 'taskId') ?: 0;
            try {
                $task = $exporter->runExportTask($taskId);
                echo json_encode($task->getJSON());
            } catch (\Throwable $exception) {
                $errorMessage = $exception->getMessage();
                $bootstrap->getLogger()->error($errorMessage, ['exception' => $exception]);
                echo json_encode(['status' => 'failed', 'error_message' => $errorMessage, 'taskId' => $taskId]);
            }
            exit;
        } elseif ($_POST['action'] == 'statusUpdate') {
            $taskId = InputInt::of(CurrentRequest::get()->request, 'taskId') ?: 0;
            try {
                $task = $exporter->getExportTaskForStatusUpdate($taskId);
                // will already have the encoded progress results in the task
                echo json_encode($task->getJSON());
            } catch (\Throwable $exception) {
                $errorMessage = $exception->getMessage();
                $bootstrap->getLogger()->error($errorMessage, ['exception' => $exception]);
                echo json_encode(['status' => 'failed', 'error_message' => $errorMessage, 'taskId' => $taskId]);
            }
            exit;
        }
    } catch (\Throwable $exception) {
        $errorMessage = $exception->getMessage();
        $bootstrap->getLogger()->error($errorMessage, ['exception' => $exception]);
    }
} else {
    $exportSizeSettings = $exporter->getExportSizeSettings();

    echo $twig->render(
        Bootstrap::MODULE_NAME . DIRECTORY_SEPARATOR . 'ehi-exporter.html.twig',
        [
            'result' => $result
            , 'exportSizeSettings' => $exportSizeSettings
            , 'memoryLimitUpdated' => $memoryLimitUpdated
            // TODO: @adunsulag add most recent exports here.
            , 'errorMessage' => $errorMessage
            , 'postAction' => $_SERVER['PHP_SELF']
            , 'site_addr_oath' => trim(OEGlobalsBag::getInstance()->get('site_addr_oath') ?? '')
            , 'assetPath' => $bootstrap->getAssetPath()
        ]
    );
}
exit;
