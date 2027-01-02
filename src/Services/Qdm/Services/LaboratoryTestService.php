<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\Qdm\Services;

use OpenEMR\Cqm\Qdm\BaseTypes\{
    DateTime,
    Interval,
    Quantity
};
use OpenEMR\Cqm\Qdm\LaboratoryTestPerformed;
use OpenEMR\Services\Qdm\Interfaces\QdmServiceInterface;
use OpenEMR\Services\Qdm\QdmRecord;

class LaboratoryTestService extends AbstractQdmService implements QdmServiceInterface
{
    private const NEGATIVE_RESULT = 'Negative';

    public function getSqlStatement(): string
    {
        // Each result with the code of its own line of the order (procedure_report.procedure_order_seq),
        // as the procedure API's OpenEMR\Services\ProcedureService pairs them. A result, or its report,
        // marked Error is left out: the results screen's statuses (proc_res_status, proc_rep_status), and
        // an HL7 result received with status X.
        $sql = "SELECT
                    O.patient_id AS pid,
                    O.encounter_id AS encounter,
                    O.procedure_order_type,
                    O.date_ordered,
                    OC.procedure_code,
                    RES.result_code,
                    RES.result,
                    RES.units,
                    RES.date,
                    RES.date_end
                FROM procedure_result RES
                    JOIN procedure_report REP ON RES.procedure_report_id = REP.procedure_report_id
                    JOIN procedure_order O ON REP.procedure_order_id = O.procedure_order_id
                    JOIN procedure_order_code OC ON O.procedure_order_id = OC.procedure_order_id
                        AND OC.procedure_order_seq = REP.procedure_order_seq
                WHERE O.procedure_order_type = 'laboratory_test' AND O.activity != 0
                AND RES.result_status <> 'error' AND REP.report_status <> 'error'
                AND (
                    NULLIF(TRIM(RES.result), '') IS NOT NULL
                    OR NOT EXISTS (
                        SELECT 1
                        FROM procedure_result AS RES2
                            JOIN procedure_report AS REP2 ON RES2.procedure_report_id = REP2.procedure_report_id
                        WHERE REP2.procedure_order_id = REP.procedure_order_id
                            AND REP2.procedure_order_seq = REP.procedure_order_seq
                            AND RES2.date <=> RES.date
                            AND RES2.result_status <> 'error'
                            AND REP2.report_status <> 'error'
                            AND NULLIF(TRIM(RES2.result), '') IS NOT NULL
                    )
                )
                AND " . self::countedFormRow('O.procedure_order_id', 'O.patient_id', QdmForm::ProcedureOrder) . "
                ";

        return $sql;
    }

    public function makeQdmModel(QdmRecord $recordObj): LaboratoryTestPerformed
    {
        $record = $recordObj->getData();
        $resultValue = $record['result'] ?? null;
        if (is_string($resultValue)) {
            $resultValue = trim($resultValue);
        }
        $resultUnit = is_string($record['units'] ?? null) ? trim($record['units']) : '';
        if (strcasecmp($resultUnit, 'percent') === 0) {
            $resultUnit = '%';
        }
        if (is_string($resultValue) && str_ends_with($resultValue, '%')) {
            $numericValue = trim(substr($resultValue, 0, -1));
            if (is_numeric($numericValue) && ($resultUnit === '' || $resultUnit === '%')) {
                $resultValue = $numericValue;
                $resultUnit = '%';
            }
        }

        $result = null;
        if (is_numeric($resultValue)) {
            $result = new Quantity([
                'value' => (float) $resultValue,
                'unit' => $resultUnit
            ]);
        } elseif (
            is_string($resultValue)
            && $resultValue !== ''
            && strcasecmp($resultValue, self::NEGATIVE_RESULT) !== 0
        ) {
            $result = $resultValue;
        }
        // A result generally should have a code however,
        // for rare occasions with values such as Negative, schematron expects a code type
        // or will throw a warning. This holds for CDA too.
        if (is_string($resultValue) && strcasecmp($resultValue, self::NEGATIVE_RESULT) === 0) {
            $result = $this->makeQdmCode('SNOMED-CT:260385009');
        }

        $qdmModel = new LaboratoryTestPerformed([
            'relevantDatetime' => new DateTime([
                'date' => $record['date']
            ]),
            'relevantPeriod' => new Interval([
                'low' => new DateTime([
                    'date' => $record['date']
                ]),
                'high' => new DateTime([
                    'date' => $record['date_end'] ?: null
                ]),
                'lowClosed' => (bool) $record['date'],
                'highClosed' => (bool) $this->validDateOrNull($record['date_end'])
            ]),
            'result' => $result,
            'resultDatetime' => new DateTime([
                'date' => $record['date']
            ])
        ]);

        $codes = $this->explodeAndMakeCodeArray($record['procedure_code']);
        foreach ($codes as $code) {
            $qdmModel->addCode($code);
        }

        return $qdmModel;
    }
}
