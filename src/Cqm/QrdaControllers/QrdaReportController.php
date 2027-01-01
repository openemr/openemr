<?php

/**
 * QrdaDocumentController.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2022 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Cqm\QrdaControllers;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Filesystem\TemporaryDirectory;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\XmlUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Qdm\MeasureCalculationException;
use OpenEMR\Services\Qrda\QrdaReportService;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

class QrdaReportController
{
    private readonly QrdaReportService $reportService;
    /** @var array<mixed> */
    public array $reportMeasures;

    public function __construct()
    {
        $this->reportService = new QrdaReportService();
        $this->reportMeasures = $this->reportService->fetchCurrentMeasures('active');
    }

    /**
     * @param $pid      mixed
     * @param $measures mixed array or string
     * @param $type     string xml, html,
     */
    public function getCategoryIReport($pid, $measures, $type = 'xml', $options = []): string
    {
        // Handle different measure parameter types
        if ($measures === '' || $measures === null || (is_array($measures) && count($measures) === 0)) {
            $measures = $this->reportMeasures;
        }
        // can be an array of measure data(measure_id,title,active or a delimited string. e.g. "CMS22;CMS69;CMS122;..."
        $measures_resolved = $this->reportService->resolveMeasuresPath($measures);
        // pass in measures with file path.
        $document = $this->reportService->generateCategoryIXml($pid, $measures_resolved);
        if ($document === '') {
            return '';
        }
        if ($type === 'html') {
            return XmlUtils::transform($document, __DIR__ . '/../../../interface/modules/zend_modules/public/xsl/qrda.xsl');
        }

        return $document;
    }

    public function getCategoryIIIReport($pid, $measures, $options = []): string
    {
        // Handle different measure parameter types
        if ($measures === '' || $measures === null || (is_array($measures) && count($measures) === 0)) {
            $measures = $this->reportMeasures;
        }
        // can be an array of measure data(measure_id,title,active or a delimited string. e.g. "CMS22;CMS69;CMS122;..."
        $measures_resolved = $this->reportService->resolveMeasuresPath($measures);
        // pass in measures with file path.
        $document = $this->reportService->generateCategoryIIIXml($pid, $measures_resolved);

        return $document;
    }

    /**
     * NEW METHOD: Get consolidated QRDA III report for preview/processing
     *
     * @param mixed $pids     Patient IDs
     * @param array $measures Measures to include
     * @param array $options  Additional options
     * @return string XML content
     */
    public function getConsolidatedCategoryIIIReport($pids = null, $measures = [], $options = []): string
    {
        // Handle different measure parameter types
        if (in_array($measures, [[], '', null], true)) {
            $measures = $this->reportMeasures;
        }

        return $this->reportService->generateConsolidatedCategoryIIIXml($pids, $measures);
    }

    public function downloadQrdaIAsZip($pids, $measures = '', string $type = 'xml', $options = []): void
    {
        $zip_path = $this->buildQrdaIZip(TemporaryDirectory::create('qrda_export_'), $pids, $measures, $type, $options);
        $this->streamZipDownload(basename($zip_path), $zip_path);
    }

    /**
     * Writes the QRDA I reports and their zip into the given directory, and saves a copy of each report in the site's documents.
     *
     * @param mixed $pids     one patient id, or an array of them
     * @param mixed $measures the requested measures, or `all`
     * @return string the path of the zip
     */
    public function buildQrdaIZip(TemporaryDirectory $temporary_directory, mixed $pids, mixed $measures = '', string $type = 'xml', mixed $options = []): string
    {
        $bypid = false;
        // Handle different measure parameter types
        if ($measures === '' || $measures === null || (is_array($measures) && count($measures) === 0)) {
            $measures = $this->reportMeasures;
        } elseif (!is_array($measures) && $measures === 'all') {
            $measures = '';
            $bypid = true;
        }

        $zip_directory = $temporary_directory->makeSubdirectory('reports');
        // local xml save directory
        $directory = OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . '/documents/' . 'cat1_reports';
        $directory .= ($bypid ? '/all_measures' : "/measures");
        if (!is_dir($directory)) {
            if (!mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new \RuntimeException(sprintf('Directory "%s" was not created', $directory));
            }
        }

        $pids = is_array($pids) ? $pids : [$pids];
        if (!$bypid) {
            foreach ($measures as $measure) {
                // measure_id arrives from POST and is spliced into two
                // filesystem paths below (`$zip_directory` under
                // this request's temporary directory and `$directory` under
                // `OE_SITE_DIR/documents/cat1_reports/measures`). Skip a value
                // that could change either path, so mkdir / glob-unlink /
                // write stay inside each base directory. The validated raw
                // value is used for both the directory name and downstream
                // report resolution to avoid a mismatch between what gets
                // cleared and what gets written.
                $dir_measure = MeasureFileName::fromMeasure($measure);
                if ($dir_measure === null) {
                    continue;
                }
                $measure_directory = $temporary_directory->makeSubdirectory('reports/' . $dir_measure);
                $local_directory = $directory . "/" . $dir_measure;
                if (!is_dir($local_directory)) {
                    if (!mkdir($local_directory, true, true) && !is_dir($local_directory)) {
                        throw new \RuntimeException(sprintf('Directory "%s" was not created', $local_directory));
                    }
                    chmod($local_directory, 0777);
                }

                // delete existing to make reporting easier with last exported reports, current.
                $glob = glob("$local_directory/*.*");
                if ($glob !== false) {
                    array_map(unlink(...), $glob);
                }
                $content = '';
                $file = '';
                // create reports
                foreach ($pids as $pid) {
                    $meta = sqlQuery("Select `fname`, `lname`, `pid` From `patient_data` Where `pid` = ?", [$pid]);
                    $file = $measure_directory . "/{$meta['pid']}_{$meta['fname']}_{$meta['lname']}." . $type;
                    $file_local = $local_directory . "/{$meta['pid']}_{$meta['fname']}_{$meta['lname']}." . $type;
                    $content = $this->getCategoryIReport($pid, $measure, $type, $options);
                    if (empty($content)) {
                        continue;
                    }
                    file_put_contents($file, $content);
                    file_put_contents($file_local, $content);
                    // in order to deal with our zip files we are going to force our garbage collector to run
                    // json_decode stores a LOT of memory with our measures so we need to collect it.  Otherwise
                    // we end up exceeding our memory usage. ~60 patients exceeds over 256MB of memory...
                    // we end up trading CPU cycles to make sure we don't blow up smaller OpenEMR installations.
                    unset($content);
                    gc_mem_caches();
                    gc_collect_cycles(); // attempt to force memory collection here.
                    if ($type === 'xml') {
                        // qrda.xsl imports the partial by relative path, so it has to ship beside it.
                        $xslDir = __DIR__ . '/../../../interface/modules/zend_modules/public/xsl/';
                        $filesystem = new Filesystem();
                        $filesystem->copy($xslDir . 'qrda.xsl', $measure_directory . '/qrda.xsl', true);
                        $filesystem->copy(
                            $xslDir . '_narrative-block-attrs.xsl',
                            $measure_directory . '/_narrative-block-attrs.xsl',
                            true
                        );
                    }
                }
            }
            $zip_name = 'QRDA1_' . MeasureFileName::zipLabel($measures) . '_' . time() . '.zip';
        } elseif ($bypid) {
            $content = '';
            $file = '';
            foreach ($pids as $pid) {
                $meta = sqlQuery("Select `fname`, `lname`, `pid` From `patient_data` Where `pid` = ?", [$pid]);
                $file = $zip_directory . "/{$meta['pid']}_{$meta['fname']}_{$meta['lname']}." . $type;
                $file_local = $directory . "/{$meta['pid']}_{$meta['fname']}_{$meta['lname']}." . $type;
                $content = $this->getCategoryIReport($pid, '', $type, $options);
                if (empty($content)) {
                    continue;
                }
                file_put_contents($file, $content);
                file_put_contents($file_local, $content);
                unset($content);
                unset($file);
            }
            $zip_name = "ep_measures_" . time() . ".zip";
        }

        $save_path = $temporary_directory->path . '/' . $zip_name;
        $zip = new \ZipArchive();
        $ret = $zip->open($save_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        if ($ret !== true) {
            throw new \RuntimeException(sprintf('Zip file "%s" was not created due to "%s"', $save_path, $ret));
        }

        // A patient's report has the same file name for every measure, so several measures need a folder each.
        $folder_per_measure = is_array($measures) && count($measures) > 1;
        foreach (Finder::create()->files()->in($zip_directory) as $file) {
            $entry = $file->getFilename();
            if ($folder_per_measure) {
                $entry = $file->getRelativePath() . '/' . $entry;
            }
            $zip->addFile($file->getPathname(), $entry);
        }
        $zip->close();
        $temporary_directory->removeSubdirectory('reports');

        return $save_path;
    }


    public function downloadQrdaIII($pids, $measures = '', $options = [], $consolidated = false): void
    {
        if ($consolidated) {
            // Use the consolidated download
            $this->downloadConsolidatedQrdaIII($pids, $measures, $options);
            return;
        }

        // Your existing individual download logic
        if ($measures === '' || $measures === null || (is_array($measures) && count($measures) === 0)) {
            $measures = $this->reportMeasures;
        } elseif (!is_array($measures) && $measures === 'all') {
            $measures = $this->reportMeasures;
        }

        // Create temporary zip directory
        $temporary_directory = TemporaryDirectory::create('qrda3_export_');
        $zip_directory = $temporary_directory->makeSubdirectory('reports');

        // Create local storage directory for permanent copies
        $directory = OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . DIRECTORY_SEPARATOR . 'documents' . DIRECTORY_SEPARATOR . 'cat3_reports';
        if (!is_dir($directory)) {
            if (!mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new \RuntimeException(sprintf('Directory "%s" was not created', $directory));
            }
        }

        // Clean up existing files in local directory
        $glob = glob("$directory/*.*");
        if ($glob !== false) {
            array_map(unlink(...), $glob);
        }

        $pids = is_array($pids) ? $pids : [$pids];

        // Generate files for each measure
        foreach ($measures as $measure) {
            // measure_id reaches the `$filename = $measure_id . ...` sinks
            // below (and the error-path file_put_contents) as a path
            // component. Skip a value that could change the path, so the
            // writes stay inside $zip_directory. The validated raw value is
            // used for both the filename and the downstream report call to
            // avoid a mismatch between the file name and the resolved measure.
            $measure_id = MeasureFileName::fromMeasure($measure);
            if ($measure_id === null) {
                continue;
            }

            try {
                $xml = $this->getCategoryIIIReport($pids, $measure_id, $options);
            } catch (MeasureCalculationException $e) {
                // Leave the measure out and say so in the zip, so the other measures still export
                ServiceContainer::getLogger()->error('QRDA III measure not calculated', ['measure' => $e->measureId, 'exception' => $e]);
                file_put_contents(
                    $zip_directory . DIRECTORY_SEPARATOR . $e->measureId . '_NOT_CALCULATED.txt',
                    $e->measureId . ': ' . xl('this measure cannot be calculated by the eCQM calculation engine') . "\n"
                );
                continue;
            }

            if (empty($xml)) {
                continue;
            }
            // Determine filename based on patient count
            if (count($pids) === 1 && !empty($pids[0])) {
                $meta = sqlQuery("SELECT `fname`, `lname`, `pid` FROM `patient_data` WHERE `pid` = ?", [$pids[0]]);
                $filename = $measure_id . '_' . $meta['pid'] . '_' . $meta['fname'] . '_' . $meta['lname'] . ".xml";
            } else {
                $filename = $measure_id . "_selected_patients.xml";
            }

            // Save to both temporary zip directory and permanent local directory
            $zip_file = $zip_directory . DIRECTORY_SEPARATOR . $filename;
            $local_file = $directory . DIRECTORY_SEPARATOR . $filename;

            file_put_contents($zip_file, $xml);
            // Saving to files was 2015 testing method we cert to. Since add consolidations of reports, it's no longer necessary.
            // 08-11-2025 sjp
            // file_put_contents($local_file, $xml);

            // Force garbage collection to manage memory usage
            unset($xml);
            gc_mem_caches();
            gc_collect_cycles();
        }

        // Create zip filename
        $zip_name = 'QRDA3_' . MeasureFileName::zipLabel($measures) . '_' . time() . '.zip';
        $zip_path = $temporary_directory->path . DIRECTORY_SEPARATOR . $zip_name;

        // Create zip archive
        $zip = new \ZipArchive();
        $ret = $zip->open($zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        if ($ret !== true) {
            throw new \RuntimeException(sprintf('Zip file "%s" was not created due to error code: %s', $zip_path, $ret));
        }

        // Add files to zip
        $dir = opendir($zip_directory);
        while (($filename = readdir($dir)) !== false) {
            $file_path = $zip_directory . DIRECTORY_SEPARATOR . $filename;
            if (is_file($file_path)) {
                $zip->addFile($file_path, $filename);
            }
        }
        closedir($dir);
        $zip->close();
        $temporary_directory->removeSubdirectory('reports');

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        // Log the event
        EventAuditLogger::getInstance()->newEvent(
            "qrda3-export",
            $session->get('authUser'),
            $session->get('authProvider'),
            1,
            "QRDA3 download - " . count($measures) . " measures, " . count($pids) . " patients"
        );

        // Stream download
        $this->streamZipDownload($zip_name, $zip_path);
    }

    /**
     * Helper method to stream zip download
     */
    protected function streamZipDownload(string $filename, string $file_path): never
    {
        // Clean any output
        ob_clean();

        // Set download headers
        header("Pragma: public");
        header("Expires: 0");
        header("Cache-Control: must-revalidate, post-check=0, pre-check=0");
        header("Cache-Control: private", false);
        header('Content-type: application/zip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header("Content-Transfer-Encoding: binary");
        header("Content-Length: " . filesize($file_path));

        // Output file
        flush();
        readfile($file_path);
        flush();

        exit;
    }

    /**
     * NEW METHOD: Download consolidated QRDA III containing all measures
     *
     * @param mixed $pids     Patient IDs (if empty, uses all patients)
     * @param array $measures Measures to include (if empty, uses all active)
     * @param array $options  Additional options
     */
    public function downloadConsolidatedQrdaIII($pids = null, $measures = [], $options = []): void
    {
        try {
            // Handle different measure parameter types
            if (in_array($measures, [[], '', null], true)) {
                $measures = $this->reportMeasures;
            } elseif (!is_array($measures) && $measures === 'all') {
                $measures = $this->reportMeasures;
            }

            // Generate consolidated QRDA III XML
            $xml = $this->reportService->generateConsolidatedCategoryIIIXml($pids, $measures);

            // Generate filename
            $filename = $this->reportService->getConsolidatedFilename();

            // Save file locally. Placeholder for future use.

            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            // Log the event
            EventAuditLogger::getInstance()->newEvent(
                "qrda3-consolidated-export",
                $session->get('authUser'),
                $session->get('authProvider'),
                1,
                "QRDA III Consolidated download - " . count($measures) . " measures"
            );

            // Stream download to browser
            $this->streamXmlDownload($filename, $xml);
        } catch (MeasureCalculationException $e) {
            // A consolidated report covers every measure, so one that cannot be calculated stops it
            ServiceContainer::getLogger()->error('Consolidated QRDA III measure not calculated', ['measure' => $e->measureId, 'exception' => $e]);
            http_response_code(422);
            echo text(
                xl('Error generating consolidated QRDA III report') . ': ' . $e->measureId . ' '
                . xl('cannot be calculated by the eCQM calculation engine. Remove it from the selection and try again.')
            );
        } catch (\Throwable $e) {
            error_log("Consolidated QRDA III download failed: " . $e->getMessage());

            // Send error response
            http_response_code(500);
            echo text(xl('Error generating consolidated QRDA III report. See the error log for details.'));
            exit;
        }
    }

    /**
     * Helper method to stream XML download
     */
    private function streamXmlDownload(string $filename, string $content): void
    {
        // Clean any output
        ob_clean();

        // Set download headers
        header("Pragma: public");
        header("Expires: 0");
        header("Cache-Control: must-revalidate, post-check=0, pre-check=0");
        header("Cache-Control: private", false);
        header('Content-type: application/xml');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header("Content-Transfer-Encoding: binary");
        header("Content-Length: " . strlen($content));

        // Output content
        flush();
        echo $content;
        flush();
        exit;
    }
}
