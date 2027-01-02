<?php

/**
 * Locates and loads eCQM measure definitions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2021 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\Qdm;

use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\Filesystem\Filesystem;

class MeasureService
{
    public function __construct()
    {
    }

    /**
     * Get measure sources with dynamic path building
     * The 'openemr/oe-cqm-parsers' path is built at runtime using the global cqm_performance_period
     */
    public static function fetchMeasureSourceOptions(): array
    {
        $reporting_year = OEGlobalsBag::getInstance()->getString('cqm_performance_period') ?? '2023';
        $reporting_year .= '_reporting_period';

        return [
            'openemr/oe-cqm-parsers' => "/vendor/openemr/oe-cqm-parsers/$reporting_year/json_measures",
            'contrib' => '/contrib/ecqm/EP-EC-eCQM-2020-05'
        ];
    }

    /**
     * @return array<string, string> measure name => measure directory
     */
    public static function fetchMeasureOptions(): array
    {
        $measureSources = self::fetchMeasureSourceOptions();
        $measureSourcePath = $measureSources['openemr/oe-cqm-parsers'];
        $measurePath = OEGlobalsBag::getInstance()->getProjectDir() . $measureSourcePath;
        $options = [];

        foreach (glob("$measurePath/*", GLOB_ONLYDIR) as $measureDirectory) {
            $options[basename($measureDirectory)] = $measureDirectory;
        }

        return $options;
    }

    public static function fetchMeasuresPath(): string
    {
        $measureSources = self::fetchMeasureSourceOptions();
        $measureSourcePath = $measureSources['openemr/oe-cqm-parsers'];
        return OEGlobalsBag::getInstance()->getProjectDir() . $measureSourcePath;
    }

    /**
     * Given a full path to the measure directory, get the paths to the
     * measure file, and the value sets file.
     *
     * @param  $measurePath
     * @return string[]
     */
    public static function fetchMeasureFiles($measurePath): array
    {
        return [
            'measure' => $measurePath . '/' . basename((string) $measurePath) . '.json',
            'valueSets' => $measurePath . '/value_sets.json'
        ];
    }

    /**
     * @return list<array<mixed>>
     */
    public static function fetchAllMeasuresArray($measures = []): array
    {
        $measureObjects = [];
        foreach ($measures as $measure) {
            $measureObjects[] = self::fetchMeasureJson($measure);
        }
        return $measureObjects;
    }

    /**
     * Reads a measure definition, decoded or as raw JSON text.
     *
     * @return ($assoc is true ? array<mixed> : string)
     * @throws \Symfony\Component\Filesystem\Exception\IOException when the measure file cannot be read
     * @throws \JsonException when the measure file is not valid JSON
     * @throws \UnexpectedValueException when the measure file does not hold a JSON object or array
     */
    public static function fetchMeasureJson($measure, $assoc = true)
    {
        $measureFiles = MeasureService::fetchMeasureFiles($measure);
        $json = (new Filesystem())->readFile($measureFiles['measure']);
        if (!$assoc) {
            return $json;
        }
        $decoded = Json::decode($json);
        if (!is_array($decoded)) {
            throw new \UnexpectedValueException('Measure file does not hold a JSON object: ' . $measureFiles['measure']);
        }
        return $decoded;
    }

    /**
     * Get the current reporting year from global configuration
     *
     * @return string
     */
    public static function getCurrentReportingYear(): string
    {
        return OEGlobalsBag::getInstance()->getString('cqm_performance_period') ?? '2023';
    }

    /**
     * Validate that the reporting year has measure files available
     *
     * @param string $year
     * @return bool
     */
    public static function validateReportingYear($year = null): bool
    {
        $year ??= self::getCurrentReportingYear();

        $tempGlobal = OEGlobalsBag::getInstance()->getString('cqm_performance_period');
        OEGlobalsBag::getInstance()->set('cqm_performance_period', $year);

        $measureSources = self::fetchMeasureSourceOptions();
        $measurePath = OEGlobalsBag::getInstance()->getProjectDir() . $measureSources['openemr/oe-cqm-parsers'];

        // Restore original global
        OEGlobalsBag::getInstance()->set('cqm_performance_period', $tempGlobal);

        return is_dir($measurePath) && count(glob("$measurePath/*", GLOB_ONLYDIR)) > 0;
    }
}
