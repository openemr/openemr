<?php

/**
 * Main class for EhiExporter for exporting data from the db
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 *
 * @author    Stephen Nielson <snielson@discoverandchange.com
 * @copyright Copyright (c) 2023 OpenEMR Foundation, Inc
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\EhiExporter\Services;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\FileUtils;
use OpenEMR\Common\Utils\XmlUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\Export\ExportException;
use OpenEMR\Modules\EhiExporter\Bootstrap;
use OpenEMR\Modules\EhiExporter\Models;
use OpenEMR\Modules\EhiExporter\Models\EhiExportJob;
use OpenEMR\Modules\EhiExporter\Models\EhiExportJobTask;
use OpenEMR\Modules\EhiExporter\Models\ExportKeyDefinition;
use OpenEMR\Modules\EhiExporter\Models\ExportResult;
use OpenEMR\Modules\EhiExporter\Models\ExportState;
use OpenEMR\Modules\EhiExporter\Services\EhiExportJobService;
use OpenEMR\Modules\EhiExporter\Services\EhiExportJobTaskService;
use OpenEMR\Modules\EhiExporter\TableDefinitions\ExportClinicalNotesFormTableDefinition;
use OpenEMR\Modules\EhiExporter\TableDefinitions\ExportContactTableDefinition;
use OpenEMR\Modules\EhiExporter\TableDefinitions\ExportEsignatureTableDefinition;
use OpenEMR\Modules\EhiExporter\TableDefinitions\ExportFormsGroupsEncounterTableDefinition;
use OpenEMR\Modules\EhiExporter\TableDefinitions\ExportOnsiteMailTableDefinition;
use OpenEMR\Modules\EhiExporter\TableDefinitions\ExportOnsiteMessagesTableDefinition;
use OpenEMR\Modules\EhiExporter\TableDefinitions\ExportPersonTableDefinition;
use OpenEMR\Modules\EhiExporter\TableDefinitions\ExportTrackAnythingFormTableDefinition;
use OpenEMR\Services\DocumentService;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Rfc4122\UuidV4;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Session\Session;
use Twig\Environment;

use function xl;

class EhiExporter
{
    const EHI_DOCUMENT_CATEGORY = "EHI Export Zip File";

    /**
     * The folder name that export documents are stored in.
     */
    const EHI_DOCUMENT_FOLDER = 'system-ehi-export';

    // A task's inputs and outputs are its children (task_input.task_id, task_output.task_id), and a review request's
    // history is its child (patient_review_event.request_id), so they are only reached by following child keys.
    const PARENT_FK_TABLES_TRAVERSAL = ['patient_data', 'insurance_data', 'eligibility_verification', 'form_vitals'
        , 'lbt_data',  'lbf_data', 'patient_tracker', 'documents', 'form_track_anything', 'contact', 'task'
        , 'patient_review_request'];
    /**
     * Binary uuids that the uuid registry doesn't cover: written to the CSV as uuid strings, as `uuid` is. That's the
     * task tables' references and a review request's own uuid, which the queue issues. Other tables' binary columns
     * (documents.drive_uuid, form_vitals_calculation_*.fvc_uuid) are written as stored.
     */
    private const BINARY_UUID_COLUMNS = [
        'patient_review_request' => ['uuid'],
        'task' => ['focus_uuid', 'requester_uuid', 'owner_uuid', 'part_of_uuid'],
        'task_input' => ['value_uuid'],
        'task_output' => ['value_uuid'],
    ];
    const ZIP_MIME_TYPE = "application/zip";
    const PATIENT_TASK_BATCH_FETCH_LIMIT = 5000;
    const CYCLE_MAX_ITERATIONS_LIMIT = 1500;

    // average size we estimate to be 100KB per patient in data exports so we will add that up per patient
    const PATIENT_SIZE_PER_RECORD = 100 * 1024;

    private readonly LoggerInterface $logger;
    private readonly EhiExportJobTaskService $taskService;
    private readonly CryptoInterface $cryptoGen;
    private readonly EhiExportJobService $jobService;

    private ?Session $session = null;

    public function __construct(
        private readonly string $xmlConfigPath,
        private Environment $twig,
        ?LoggerInterface $logger = null,
        private readonly Filesystem $filesystem = new Filesystem(),
    ) {
        $this->logger = $logger ?? ServiceContainer::getLogger();
        $this->taskService = new EhiExportJobTaskService();
        $this->jobService = new EhiExportJobService();
        $this->twig = $twig;
        $this->cryptoGen = ServiceContainer::getCrypto();
    }

    public function setSession(Session $session): void
    {
        $this->session = $session;
    }


    public function createExportPatientJob(int $pid, bool $includePatientDocuments, int $defaultZipSize)
    {
        $patientPids = [$pid];
        $job = null;
        try {
            $job = $this->createJobForRequest($patientPids, $includePatientDocuments, $defaultZipSize);
        } catch (\Throwable $exception) {
            if ($job !== null) {
                $job->setStatus("failed");
                try {
                    $this->jobService->update($job);
                } catch (\Throwable $exception) {
                    $this->logger->error("Failed to mark job as failed ", ['exception' => $exception]);
                    return $job;
                }
            }
            throw $exception;
        }
        return $job;
    }

    public function createExportPatientPopulationJob(bool $includePatientDocuments, int $defaultZipSize): EhiExportJob
    {
        $job = null;
        try {
            $sql = "SELECT pid FROM patient_data"; // We do everything here
            $patientPids = QueryUtils::fetchTableColumn($sql, 'pid', []);
            $job = $this->createJobForRequest($patientPids, $includePatientDocuments, $defaultZipSize);
        } catch (\Throwable $exception) {
            if ($job !== null) {
                $job->setStatus("failed");
                try {
                    $this->jobService->update($job);
                } catch (\Throwable $exception) {
                    $this->logger->error("Failed to mark job as failed ", ['exception' => $exception]);
                    return $job;
                }
            }
            throw $exception;
        }
        return $job;
    }

    public function exportPatient(int $pid, bool $includePatientDocuments, $defaultZipSize)
    {
        $patientPids = [$pid];
        $job = null;
        try {
            $job = $this->createJobForRequest($patientPids, $includePatientDocuments, $defaultZipSize);
            return $this->processJob($job);
        } catch (\Throwable $exception) {
            if ($job !== null) {
                $job->setStatus("failed");
                try {
                    $this->jobService->update($job);
                } catch (\Throwable $exception) {
                    $this->logger->error("Failed to mark job as failed ", ['exception' => $exception]);
                    return $job;
                }
            }
            throw $exception;
        }
    }
    public function exportAll(bool $includePatientDocuments, $defaultZipSize): EhiExportJob
    {
        $job = null;
        try {
            $sql = "SELECT pid FROM patient_data"; // We do everything here
            $patientPids = QueryUtils::fetchTableColumn($sql, 'pid', []);
            $job = $this->createJobForRequest($patientPids, $includePatientDocuments, $defaultZipSize);
            return $this->processJob($job);
        } catch (\Throwable $exception) {
            if ($job !== null) {
                $job->setStatus("failed");
                try {
                    $this->jobService->update($job);
                } catch (\Throwable $exception) {
                    $this->logger->error("Failed to mark job as failed ", ['exception' => $exception]);
                    return $job;
                }
            }
            throw $exception;
        }
    }

    /**
     * @param int $defaultZipSize
     * @return EhiExportJob
     * @throws \Exception
     */
    private function createJobForRequest(array &$patientPids, bool $includePatientDocuments, $defaultZipSize)
    {

        // TODO: @adunsulag need to store the max size.  If the size is over 4000MB we reject it as the max zip size
        // can be 4GB or 4096 MB which if we have 4000MB of patient documents gives us still 96MB to handle all the db
        // which would be around 1818 patients assuming a patient average doc size of 2.2MB.  96MB of export data should
        // fairly easily cover the DB data for 1818 patients which is highly compressible.
        if ($defaultZipSize > 4000) {
            throw new \InvalidArgumentException("Zip size is too large, please reduce the size to be less than 4000MB");
        }

        $job = new EhiExportJob();
        $job->uuid = UuidV4::uuid4();
        $job->include_patient_documents = $includePatientDocuments;
        $job->addPatientIdList($patientPids);
        $job->setDocumentLimitSize($defaultZipSize * 1024 * 1024); // set our max size in bytes
        $updatedJob = $this->jobService->insert($job);

        // now create the job tasks
        $jobTasks = $this->createExportTasksFromJob($job);
        if (empty($jobTasks)) {
            $job->setStatus("failed"); // no tasks to process, we mark as failed.
        } else {
            foreach ($jobTasks as $jobTask) {
                $job->addJobTask($jobTask);
            }
        }
        return $updatedJob;
    }

    /**
     * @return mixed
     * @throws \Exception
     */
    private function processJob(EhiExportJob $job)
    {
        $jobTasks = $this->createExportTasksFromJob($job);
        if (empty($jobTasks)) {
            $job->setStatus("failed"); // no tasks to process, we mark as failed.
        }
        foreach ($jobTasks as $jobTask) {
            $jobTask = $this->processJobTask($jobTask);
            if ($jobTask->getStatus() === 'failed') {
                $job->setStatus($jobTask->getStatus());
            }
            $job->addJobTask($jobTask);
        };
        if ($job->getStatus() !== 'failed') {
            $job->setStatus('completed');
        }
        return $this->jobService->update($job);
    }

    /**
     * @param array $patientPids
     * @throws \Exception
     */
    private function createExportTasksFromJob(EhiExportJob $job): array
    {
        $hasMorePatients = true;
        $iterations = -1;
        $fetchLimit = self::PATIENT_TASK_BATCH_FETCH_LIMIT;
        $tasks = [];
        $task = new EhiExportJobTask();
        $task->ehi_export_job_id = $job->getId();
        $task->ehiExportJob = $job;
        $jobPatientIds = $job->getPatientIds();
        $jobPatientIdsCount = count($jobPatientIds);

        if (!$job->include_patient_documents) {
            return $this->createExportTasksFromJobWithoutDocuments($job, $jobPatientIds, $jobPatientIdsCount);
        }

        $currentDocumentSize = 0; // we want to start at 0 for our iterations
        while ($hasMorePatients && $iterations++ < self::CYCLE_MAX_ITERATIONS_LIMIT) {
            $limitPos = $iterations * $fetchLimit;
            $fetch = ($limitPos + $fetchLimit) >= $jobPatientIdsCount ? ($jobPatientIdsCount - $limitPos) : $fetchLimit;
            $pidSlice = array_slice($jobPatientIds, $limitPos, $fetch);
            $sql = "SELECT sum(size) AS total_size,foreign_id AS pid FROM `documents` WHERE foreign_id > 0 AND foreign_id IN ( "
                . str_repeat("?, ", count($pidSlice) - 1) . "? )  GROUP BY foreign_id ";

            $patientDocumentSizes = QueryUtils::fetchRecords($sql, $pidSlice);
            $recordCount = count($patientDocumentSizes);
            if ($recordCount < $fetchLimit) {
                $hasMorePatients = false;
            }
            for ($i = 0; $i < $recordCount; $i++) {
                $currentDocumentSize += intval($patientDocumentSizes[$i]['total_size']);
                $task->addPatientId(intval($patientDocumentSizes[$i]['pid']));
                if ($currentDocumentSize >= $job->getDocumentLimitSize()) {
                    $task = $this->taskService->insert($task);
                    $tasks[] = $task;
                    $task = new EhiExportJobTask();
                    $task->ehi_export_job_id = $job->getId();
                    $task->ehiExportJob = $job;
                    $currentDocumentSize = 0;
                }
            }
        }

        // now handle the patients that have no documents


        // we will do batches of 5000 patients at a time if they have no documents
        $hasMorePatients = true;
        $iterations = -1;
        $fetchLimit = self::PATIENT_TASK_BATCH_FETCH_LIMIT;
        $patientSizePerRecord = self::PATIENT_SIZE_PER_RECORD; // average size we estimate to be 100KB per patient in data exports so we will add that up per patient
        // maxes out at 2.5 Million patients which is a lot of patients and should be enough for most use cases
        while ($hasMorePatients && $iterations++ < self::CYCLE_MAX_ITERATIONS_LIMIT) {
            $limitPos = $iterations * $fetchLimit;
            $fetch = ($limitPos + $fetchLimit) >= $jobPatientIdsCount ? ($jobPatientIdsCount - $limitPos) : $fetchLimit;
            $pidSlice = array_slice($jobPatientIds, $limitPos, $fetch);
            $sql = "SELECT pid FROM patient_data LEFT JOIN documents ON patient_data.pid = documents.foreign_id WHERE documents.id IS NULL AND patient_data.pid IN ( "
                . str_repeat("?, ", count($pidSlice) - 1) . "? )";
            $patientRecords = QueryUtils::fetchRecords($sql, $pidSlice);
            $recordCount = count($patientRecords);
            if ($recordCount < $fetchLimit) {
                $hasMorePatients = false;
            }

            for ($i = 0; $i < $recordCount; $i++) {
                $task->addPatientId(intval($patientRecords[$i]['pid']));
                $currentDocumentSize += $patientSizePerRecord;
                if ($currentDocumentSize >= $job->getDocumentLimitSize()) {
                    $task = $this->taskService->insert($task);
                    $tasks[] = $task;
                    $task = new EhiExportJobTask();
                    $task->ehi_export_job_id = $job->getId();
                    $task->ehiExportJob = $job;
                    $currentDocumentSize = 0;
                }
            }
        }

        // at the end we add the task if we have patient ids
        if ($task->hasPatientIds()) {
            // make sure to insert the task
            $task = $this->taskService->insert($task);
            $tasks[] = $task;
        }


        return $tasks;
    }

    private function processJobTask(EhiExportJobTask $jobTask): EhiExportJobTask
    {
        $updatedJobTask = $jobTask;
        try {
            $updatedJobTask = $this->exportJobTask($jobTask);
            $updatedJobTask->setStatus("completed"); // we've finished the task
            $updatedJobTask = $this->taskService->update($updatedJobTask);
        } catch (\Throwable $exception) {
            $this->logger->error('EhiExporter: Export task {taskId} failed', [
                'taskId' => $updatedJobTask->getId(),
                'exception' => $exception,
            ]);
            $updatedJobTask->error_message = $exception->getMessage();
            $updatedJobTask->setStatus('failed');
            $updatedJobTask = $this->taskService->update($updatedJobTask);
        }
        return $updatedJobTask;
    }

    private function getXmlNode(string $path): \SimpleXMLElement
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException("Failed to find file " . $path);
        }
        return XmlUtils::loadString($contents);
    }

    private function exportJobTask(EhiExportJobTask $jobTask): EhiExportJobTask
    {
        $xmlTableStructure = $this->getXmlNode($this->xmlConfigPath . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'openemr.openemr.xml');
        $xmlMetaStructure = $this->getXmlNode($this->xmlConfigPath . DIRECTORY_SEPARATOR . 'schemaspy'
            . DIRECTORY_SEPARATOR . 'schemas' . DIRECTORY_SEPARATOR . 'openemr.meta.xml');
        $exportState = new Models\ExportState($this->logger, $xmlTableStructure, $xmlMetaStructure, $jobTask);
        try {
            return $this->exportBreadthAlgorithm($jobTask, $exportState);
        } finally {
            if ($exportState->hasTempSysDir()) {
                $this->removeTemporaryPath($exportState->getTempSysDir());
            }
        }
    }

    private function exportBreadthAlgorithm(EhiExportJobTask $jobTask, ExportState $exportState): EhiExportJobTask
    {
        $patientPids = $jobTask->getPatientIds();
        $pidKey = new Models\ExportKeyDefinition();
        $pidKey->foreignKeyTable = "patient_data";
        $pidKey->foreignKeyColumn = "pid";

        $specialTables = [
            'patient_data'
            , ExportOnsiteMessagesTableDefinition::TABLE_NAME
            , ExportOnsiteMailTableDefinition::TABLE_NAME
            , ExportEsignatureTableDefinition::TABLE_NAME
            , ExportClinicalNotesFormTableDefinition::TABLE_NAME
            , ExportFormsGroupsEncounterTableDefinition::TABLE_NAME
            , ExportTrackAnythingFormTableDefinition::TABLE_NAME
            , ExportContactTableDefinition::TABLE_NAME
            , ExportPersonTableDefinition::TABLE_NAME
        ];
        foreach ($specialTables as $table) {
            // some tables are not installed yet and must be skipped if they do not exist
            // such as the ExportClinicalNotesFormTableDefinition::TABLE_NAME which must be specially handled
            if (QueryUtils::existsTable($table)) {
                $tableDefinition = $exportState->createTableDefinition($table);
                $tableDefinition->addKeyValueList($pidKey, $patientPids);
                $exportState->addTableDefinition($tableDefinition);
            }
        }

        $maxCycleLimit = self::CYCLE_MAX_ITERATIONS_LIMIT;
        $iterations = 0;

        /**
         * We go through a queue of the tables to do a breadth first traversal of the foreign key
         * links of each table.  We do this so we can grab the largest amount of datasets and minimize
         * rework as much as possible.
         * We grab all of the key definitions for each table and loop primarily through parent relationships
         * (IE where the table has a column with a foreign key that points to another table, ie its parent relationship)
         * In limited cases (such as patient_data and a few others) we grab the child relationships (IE where another table has a column with a foreign key that points to the current table)
         *
         * We loop through each of the tables and we track the actual key values (both FK&PK) in order to avoid grabbing the same datasets
         * at the same time.  Granted this could end up holding a ton of data in memory especially for keys with string values and we will need to bench mark this for performance
         * We write out the data records to disk as a csv file and then record tabulated result data of the total records written.
         * If a table has been processed previously but is reached again via a different key relationship it will be added to the queue
         * to be processed again ONLY IF there is new key values that are added.
         * This means that some tables will be written out to disk multiple times, which creates some redundancy.
         * For simplicity we just grab the entire unioned data set from all of the keys for that table and then rewrite over the same file.
         * Additional optimizations work could be done to make this more efficient but I chose in the interest of time for a working algorithm
         * than a highly efficient algorithm that would take more time to implement.
         *
         * Once the data has been exported, the exporter will grab all of the documents and export them to the zip file
         * as well.  If there are dependent assets for linked tables (such as images in the case of the pain map form)
         * those also get exported.
         *
         * For safety purposes we limit our max cycles that we will iterate through the tables in order to avoid
         * any kind of infinite loop routine.
         */
        while ($exportState->hasTableDefinitions() && $iterations++ <= $maxCycleLimit) {
            $tableDefinition = $exportState->getNextTableDefinitionToProcess();
            // otherwise if we have no records we skip as well.
            $records = $tableDefinition->getRecords();
            if (empty($records)) {
                continue;
            }

            $keyDefinitions = $exportState->getKeyDataForTable($tableDefinition);
            if ($tableDefinition->table === null) {
                throw new \RuntimeException('Export table definition has no table name');
            }
            // write out the csv file
            $this->writeCsvFile($jobTask, $records, $tableDefinition->table, $exportState->getTempSysDir(), $tableDefinition->getColumnNames());
            $exportState->addExportResultTable($tableDefinition->table, count($records));
            $jobTask->exportedResult = $exportState->getExportResult();
            $this->taskService->update($jobTask); // for progress updates
            $tableDefinition->setHasNewData(false);
            if (!empty($keyDefinitions)) {
                foreach ($keyDefinitions['keys'] as $keyDefinition) {
                    if (!($keyDefinition instanceof ExportKeyDefinition)) {
                        throw new \RuntimeException("Invalid key definition");
                    }
                    $foreignKeyTableDefinition = $keyDefinitions['tables'][$keyDefinition->foreignKeyTable];
                    // we process ALL parent keys, or if it is a child key we only process a select few of these keys.
                    if ($this->shouldProcessForeignKey($keyDefinition)) {
                        foreach ($records as $record) {
                            $keyColumnName = $keyDefinition->localColumn;
                            // we have in some cases a need to override the local value such as with our list_options
                            // table so we can handle some more dynamic values here.
                            if (isset($keyDefinition->localValueOverride)) {
                                $recordValue = $keyDefinition->localValueOverride;
                            } else {
                                $recordValue = $record[$keyColumnName] ?? null;
                            }
                            if (isset($recordValue)) {
                                $foreignKeyTableDefinition->addKeyValue($keyDefinition, $recordValue);
                            }
                        }
                        // we only add it to be processed if there is new data to do so.
                        if ($foreignKeyTableDefinition->hasNewData()) {
                            // if the table already is in the queue the operation is a noop
                            $exportState->addTableDefinition($foreignKeyTableDefinition);
                        }
                    }
                }
            }
        }
        $this->exportCustomTables($jobTask, $exportState);
        if ($iterations > $maxCycleLimit) {
            throw new \RuntimeException("Max iterations reached, check for cyclic dependencies");
        }
        $exportedResult = $exportState->getExportResult();
        $document = $this->generateZipfile($jobTask, $exportedResult, $exportState);
        $documentService = new DocumentService();
        if (!empty($this->session)) {
            $documentService->setSession($this->session);
        }
        $exportedResult->downloadLink = $documentService->getDownloadLink($document->get_id());
        $jobTask->exportedResult = $exportedResult;
        $jobTask->document = $document;
        $jobTask->export_document_id = $document->get_id();
        return $jobTask;
    }

    private function generateZipfile(EhiExportJobTask $jobTask, ExportResult $exportedResult, ExportState $exportState): \Document
    {
        $tempDir = OEGlobalsBag::getInstance()->getString('temporary_files_dir');
        if (!file_exists($tempDir)) {
            throw new \RuntimeException("Could not access globals temporary_files_dir location. Verify the property is set correctly and the webserver has write access to the location.");
        }

        $zipName = uniqid('ehi-export-') . '.zip';
        // ZipArchive creates its file with the default mode, so keep it in a directory only this user can open.
        $zipDir = $tempDir . DIRECTORY_SEPARATOR . uniqid('ehi-export-', true);
        $zipOutput = $zipDir . DIRECTORY_SEPARATOR . $zipName;
        $this->filesystem->mkdir($zipDir, 0700);
        try {
            $this->writeZipFile($jobTask, $exportedResult, $exportState, $zipOutput);
            return $this->createDatabaseDocumentFromZip($jobTask, $zipOutput, $zipName);
        } finally {
            $this->removeTemporaryPath($zipDir);
        }
    }

    private function writeZipFile(EhiExportJobTask $jobTask, ExportResult $exportedResult, ExportState $exportState, string $zipOutput): void
    {
        $zip = new \ZipArchive();
        $openStatus = $zip->open($zipOutput, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        if ($openStatus !== true) {
            throw new \RuntimeException("Failed to open zip archive at location " . $zipOutput);
        }
        try {
            foreach ($exportedResult->exportedTables as $result) {
                if ($this->shouldExportAdditionalAssets($result->tableName)) {
                    $this->exportAdditionalAssets($zip, $result->tableName);
                }
                $taskResultContents = $this->getCsvFileContents($exportState, $result->tableName);
                $addedToZip = $zip->addFromString($result->tableName . '.csv', $taskResultContents);
                if (!$addedToZip) {
                    $this->logger->error("EhiExporter: Failed to add {tableName} to zip file", ['tableName' => $result->tableName]);
                    throw new \Exception("Failed to add " . $result->tableName . " to zip file");
                }
            }
            if ($jobTask->ehiExportJob->include_patient_documents) {
                $this->addPatientDocuments($exportState, $exportedResult, $zip, $jobTask->getPatientIds());
            }
            $this->addDocumentationReadme($zip);
        } finally {
            // PHP writes an archive that is still open to disk when it destroys the object, which on a
            // failure can be after the caller has removed the file. Close it here so that can't happen.
            $saved = $zip->close();
        }
        if (!$saved) {
            $this->logger->error('EhiExporter: Failed to save zip file at {path}', ['path' => $zipOutput]);
            throw new \Exception("Failed to generate zip file for job " . $jobTask->ehi_task_id . " zip status is " . $zip->status);
        }
    }

    /**
     * Removes a file or directory that holds exported patient data. A failure is logged, not thrown: it must not
     * replace the error that ended the export, or fail an export whose document is already saved.
     */
    private function removeTemporaryPath(string $path): void
    {
        try {
            $this->filesystem->remove($path);
        } catch (IOException $exception) {
            $this->logger->error('EhiExporter: Failed to remove temporary export data at {path}', [
                'path' => $path,
                'exception' => $exception,
            ]);
        }
    }

    private function getCsvFileContents(ExportState $state, string $tableName): string
    {
        // now we need to decrypt the contents and add them to the export.
        $filePath = $state->getTempSysDir() . DIRECTORY_SEPARATOR . $tableName . '.csv';
        if (file_exists($filePath)) {
            $contents = file_get_contents($filePath);
            return $this->cryptoGen->decryptFromFilesystem($contents);
        }
        return "";
    }

    private function createDatabaseDocumentFromZip(EhiExportJobTask $jobTask, string $zipLocation, string $zipName): \Document
    {
        $folder = self::EHI_DOCUMENT_FOLDER;
        $categoryId = QueryUtils::fetchSingleValue('Select `id` FROM categories WHERE name=?', 'id', [self::EHI_DOCUMENT_CATEGORY]);
        if ($categoryId === null) {
            throw new ExportException("document category id does not exist in system");
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $higherLevelPath = "";
        $pathDepth = 1;
        $owner = $session->get('authUserID');  // userID
        $thumbnailTmpLocation = null;
        $dateExpires = null;
        $data = file_get_contents($zipLocation);
        $document = new \Document();
        // I don't like how we use the $patient_id for the folder... but it is what it is
        $result = $document->createDocument(
            $folder,
            $categoryId,
            $zipName,
            self::ZIP_MIME_TYPE,
            $data,
            $higherLevelPath,
            $pathDepth,
            $owner,
            $thumbnailTmpLocation,
            $dateExpires,
            $jobTask->ehi_task_id,
            EhiExportJobTaskService::TABLE_NAME
        );
        if (!empty($result)) {
            throw new \RuntimeException("Failed to save document for task. Message: " . $result);
        }
        return $document;
    }

    private function exportCustomTables(EhiExportJobTask $jobTask, Models\ExportState $state): void
    {
        // if we have to do anything custom that is different than our custom table definition
    }

    private function shouldProcessForeignKey(Models\ExportKeyDefinition $definition): bool
    {
        // we don't want to traverse keys that are not unique as we risk jeopardizing patient data following the references
        if ($this->isNonUniqueKey($definition)) {
            return false;
        }
        if ($definition->keyType === 'parent') {
            return true; // we process parent keys as we want to traverse all of the data
        }
        if ($definition->keyType === 'child') {
            $tableName = $definition->localTable;
            // TODO: @adunsulag need to test and make sure we get eligibility_verification AND benefit_eligibility as part of our export here.
            $parentTraversalTables = self::PARENT_FK_TABLES_TRAVERSAL;
            return in_array($tableName, $parentTraversalTables, true);
        }
        return false;
    }

    private function isNonUniqueKey(ExportKeyDefinition $definition)
    {
        // everything in the forms table is ALREADY grabbed from the pid id so we don't need to try and grab some the
        // non-unique key form_id here since the data is already fetched that is related to the patient (assuming the forms
        // are filled out from the code properly)
        // the only form that misbehaves this way is the form_clinical_notes which has no pid column and needs to be
        // handled separately, we'll grab it like we do the esignatures.
        if ($definition->foreignKeyTable === 'forms' && $definition->foreignKeyColumn === 'form_id') {
            return true;
        }
        // procedure_order_seq is not a unique key and we grab the records already with procedure_order_id in these cases
        if ($definition->foreignKeyTable === 'procedure_order_code' && $definition->foreignKeyColumn === 'procedure_order_seq') {
            return true;
        }
    }

    private function shouldExportAdditionalAssets($tableName): bool
    {
        $additionalAssets = ['form_painmap'];
        return in_array($tableName, $additionalAssets);
    }
    private function exportAdditionalAssets(\ZipArchive $zip, $tableName): void
    {
        $additionalAssets = [
            'form_painmap' => [
                ['name' => 'images/painmap.png', 'path' => OEGlobalsBag::getInstance()->get('webserver_root') . "/interface/forms/painmap/templates/painmap.png"]
            ]
        ];
        $assets = $additionalAssets[$tableName] ?? [];
        foreach ($assets as $assetsToExport) {
            if (file_exists($assetsToExport['path'])) {
                if (!$zip->addFile($assetsToExport['path'], $assetsToExport['name'])) {
                    $this->logger->error("EhiExporter: File exists but failed to export to zip", ['path' => $assetsToExport['path']]);
                }
            } else {
                $this->logger->error("EhiExporter: Failed to export additional asset as file is missing at {path}", ['path' => $assetsToExport['path']]);
            }
        }
    }

    /**
     * @param array<mixed> $records
     * @param array<string> $overrideHeaderColumns
     */
    private function writeCsvFile(EhiExportJobTask $jobTask, array $records, string $tableName, string $outputLocation, array $overrideHeaderColumns = []): int
    {
        $uuidDefinition = UuidRegistry::getUuidTableDefinitionForTable($tableName);
        $convertUuid = !empty($uuidDefinition);
        if (empty($overrideHeaderColumns)) {
            $columns = QueryUtils::listTableFields($tableName);
        } else {
            $columns = $overrideHeaderColumns;
        }
        // note I am intentionally avoiding php://temp/maxmemory here which would be more performant but runs a higher risk of files being
        // left around on the hard disk which we do not want to do.  Memory is harder to read against but does run the risk of overloading the server
        // if there isn't enough RAM or if the php ini max memory setting is too low.
        $csvFile = fopen("php://memory", 'r+');
        fputcsv($csvFile, $columns);
        $recordCount = 0;
        foreach ($records as $record) {
            if (is_array($record)) {
                $record = self::csvRecord($tableName, $record, $convertUuid);
            }
            fputcsv($csvFile, $record);
            $recordCount++;
        }
        rewind($csvFile);
        $dataContents = stream_get_contents($csvFile);
        // free up memory by closing the connection and run the garbage collector since these files could be potentially
        // huge if there is a lot of patients represented
        fclose($csvFile);
        unset($csvFile);
        $encryptedContents = $this->cryptoGen->encryptForFilesystem($dataContents);
        $fileName = $outputLocation . DIRECTORY_SEPARATOR . $tableName . '.csv';
        $contentsWritten = file_put_contents($fileName, $encryptedContents);
        if ($contentsWritten === false) {
            throw new \RuntimeException("Failed to write csv file to disk");
        }

        return $recordCount;
    }

    /**
     * A record as its CSV row: `uuid`, when the table is in the uuid registry, and the columns in
     * BINARY_UUID_COLUMNS, as uuid strings.
     *
     * @param array<mixed> $record
     * @return array<mixed>
     */
    public static function csvRecord(string $tableName, array $record, bool $convertUuid): array
    {
        $columns = self::BINARY_UUID_COLUMNS[$tableName] ?? [];
        if ($convertUuid) {
            $columns[] = 'uuid';
        }
        foreach ($columns as $column) {
            $value = $record[$column] ?? null;
            if (is_string($value) && $value !== '') {
                $record[$column] = UuidRegistry::uuidToString($value);
            }
        }
        return $record;
    }

    private function addPatientDocuments(ExportState $exportState, ExportResult $exportedResult, \ZipArchive $zip, array $patientPids): void
    {
        $tableDef = $exportState->getTableDefinitionForTable('documents');
        $documentRecords = $tableDef->getRecords();
        $docCount = 0;
        $docFolder = "documents/";
        foreach ($documentRecords as $documentRecord) {
            $documentId = $documentRecord['id'];
            $documentObj = new \Document($documentId);
            // we don't export document files that are deleted or expired documents
            if ($documentObj->is_deleted() || $documentObj->has_expired()) {
                continue;
            }
            $docName = $documentRecord['foreign_id'] . '/' . $documentObj->get_name();
            try {
                $documentContents = $documentObj->get_data();
                // we want to make sure the documents are stored by patient id they can be distinguished here.
                // store it inside of a folder called documents
                if (!$zip->addFromString($docFolder . $docName, $documentContents)) {
                    $this->logger->error("EhiExporter: Failed to add document {document} to zip file", ['document' => $docFolder . $docName, 'zipStatus' => $zip->status]);
                } else {
                    $docCount++;
                }
            } catch (\RuntimeException $exception) {
                // if the file contents can not be retrieved we get a runtime exception
                $this->logger->error(
                    "EhiExporter: Failed to add document {document} to zip file as document contents could not be retrieved",
                    ['document' => $docFolder . $docName
                    ,
                    'zipStatus' => $zip->status,
                    'exception' => $exception->getMessage()]
                );
            }
        }
        $exportedResult->exportedDocumentCount = $docCount;
    }

    public function getExportSizeSettings(): array
    {
        $maxDocSize = QueryUtils::fetchSingleValue("select max(size) as size FROM documents WHERE foreign_id != 0", 'size', []);
        $totalPatients = QueryUtils::fetchSingleValue("select count(*) as cnt FROM patient_data", 'cnt', []);
        $freeSpace = disk_free_space(OEGlobalsBag::getInstance()->get('OE_SITES_BASE'));
        if ($freeSpace === false) {
            $freeSpace = xl("Could not read disk space");
        } else {
            $freeSpace = FileUtils::getHumanReadableFileSize($freeSpace);
        }
        return [
            'php_memory_limit' => ini_get('memory_limit') ?: xl("Unknown")
            ,'max_document_size' => FileUtils::getHumanReadableFileSize($maxDocSize)
            ,'disk_free_space' =>  $freeSpace
            ,'total_patients' => $totalPatients
            ,'default_zip_size' => '500'
        ];
    }

    private function addDocumentationReadme(\ZipArchive $zip): void
    {
        $readmeContents = $this->twig->render(Bootstrap::MODULE_NAME . '/README.text.twig', [
            'webBaseUrl' => OEGlobalsBag::getInstance()->get('site_addr_oath') . OEGlobalsBag::getInstance()->getWebRoot()
            // TODO: @brady.miller do we have a latest certified release version stored anywhere?
            ,'certifiedReleaseVersion' => Bootstrap::CERTIFIED_RELEASE_VERSION
        ]);
        if (!$zip->addFromString("README", $readmeContents)) {
            $this->logger->error("EhiExporter: Failed to add README file to zip");
        }
    }

    private function createExportTasksFromJobWithoutDocuments(EhiExportJob $job, array &$jobPatientIds, int $jobPatientIdsCount): array
    {
        $tasks = [];
        $currentDocumentSize = 0;
        $task = new EhiExportJobTask();
        $task->ehi_export_job_id = $job->getId();
        $task->ehiExportJob = $job;
        $hasMorePatients = true;
        $iterations = -1;
        $fetchLimit = self::PATIENT_TASK_BATCH_FETCH_LIMIT;
        $patientSizePerRecord = self::PATIENT_SIZE_PER_RECORD;
        // maxes out at 2.5 Million patients which is a lot of patients and should be enough for most use cases
        while ($hasMorePatients && $iterations++ < self::CYCLE_MAX_ITERATIONS_LIMIT) {
            $limitPos = $iterations * $fetchLimit;
            $fetch = ($limitPos + $fetchLimit) >= $jobPatientIdsCount ? ($jobPatientIdsCount - $limitPos) : $fetchLimit;
            if ($fetch <= 0) {
                $hasMorePatients = false;
            } else {
                $pidSlice = array_slice($jobPatientIds, $limitPos, $fetch);
            }
            for ($i = 0; $i < $fetch; $i++) {
                $task->addPatientId(intval($pidSlice[$i]));
                $currentDocumentSize += $patientSizePerRecord;
                if ($currentDocumentSize >= $job->getDocumentLimitSize()) {
                    $task = $this->taskService->insert($task);
                    $tasks[] = $task;
                    $task = new EhiExportJobTask();
                    $task->ehi_export_job_id = $job->getId();
                    $task->ehiExportJob = $job;
                    $currentDocumentSize = 0;
                }
            }
        }

        // at the end we add the task if we have patient ids
        if ($task->hasPatientIds()) {
            // make sure to insert the task
            $task = $this->taskService->insert($task);
            $tasks[] = $task;
        }
        return $tasks;
    }

    public function runExportTask(int $taskId): EhiExportJobTask
    {
        $task = $this->taskService->getTaskFromId($taskId);
        if (empty($task)) {
            throw new \InvalidArgumentException("Invalid task id");
        }
        $job = $this->jobService->getJobById($task->ehi_export_job_id);
        if (empty($job)) {
            throw new \InvalidArgumentException("Invalid job id.  This should never happen and indicates there is a system error");
        }
        $task->ehiExportJob = $job;
        if ($task->getStatus() === 'completed') {
            // if the task is already complete we are just going to return it.
            return $task;
        }
        $task->setStatus('processing');
        $task->error_message = null; // a retry starts without the last attempt's error
        $updatedTask  = $this->taskService->update($task);
        return $this->processJobTask($updatedTask);
    }

    public function getExportTaskForStatusUpdate(int $taskId)
    {
        $task = $this->taskService->getTaskFromId($taskId);
        if (empty($task)) {
            throw new \InvalidArgumentException("Invalid task id");
        }
        return $task;
    }
}
