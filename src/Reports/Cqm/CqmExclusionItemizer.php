<?php

/**
 * Records a CQM report's excluded and exception patients as itemized rows.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Reports\Cqm;

use OpenEMR\Common\Utils\ValidationUtils;
use OpenEMR\Core\OEGlobalsBag;

final readonly class CqmExclusionItemizer
{
    /** The report_itemized.pass value for an excluded patient. */
    public const PASS_EXCLUDED = 2;

    /** The report_itemized.pass value for a denominator exception. */
    public const PASS_EXCEPTION = 4;

    /**
     * @param \Closure(int, int, int, int, string): void $writeItem receives the report ID, the itemized test ID,
     *     the pass value, the patient ID and the numerator title
     */
    public function __construct(
        private int $reportId,
        private int $itemizedTestId,
        private \Closure $writeItem,
    ) {
    }

    /**
     * Returns null when the current report run is not itemizing.
     */
    public static function fromGlobals(OEGlobalsBag $globals): ?self
    {
        $reportId = $globals->getInt('report_itemizing_temp_flag_and_id');
        if ($reportId === 0) {
            return null;
        }
        return new self(
            $reportId,
            $globals->getInt('report_itemized_test_id_iterator'),
            static function (int $reportId, int $itemizedTestId, int $pass, int $patientId, string $title): void {
                insertItemReportTracker($reportId, $itemizedTestId, $pass, $patientId, $title);
            },
        );
    }

    /**
     * @param array<mixed> $excludedPatientIds
     * @param array<mixed> $exceptionPatientIds
     * @throws \UnexpectedValueException if the title is not a string or a patient ID is not a positive integer
     */
    public function record(mixed $numeratorTitle, array $excludedPatientIds, array $exceptionPatientIds): void
    {
        if (!is_string($numeratorTitle)) {
            throw new \UnexpectedValueException('CQM numerator title must be a string');
        }
        $excluded = self::parsePatientIds($excludedPatientIds);
        $exceptions = self::parsePatientIds($exceptionPatientIds);

        foreach ($excluded as $patientId) {
            ($this->writeItem)($this->reportId, $this->itemizedTestId, self::PASS_EXCLUDED, $patientId, $numeratorTitle);
        }
        foreach ($exceptions as $patientId) {
            ($this->writeItem)($this->reportId, $this->itemizedTestId, self::PASS_EXCEPTION, $patientId, $numeratorTitle);
        }
    }

    /**
     * @param array<mixed> $patientIds
     * @return list<int>
     */
    private static function parsePatientIds(array $patientIds): array
    {
        $parsed = [];
        foreach ($patientIds as $patientId) {
            $pid = ValidationUtils::parsePositiveInt($patientId);
            if ($pid === null) {
                throw new \UnexpectedValueException('CQM patient ID must be a positive integer');
            }
            $parsed[] = $pid;
        }
        return $parsed;
    }
}
