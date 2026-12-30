<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\Qdm\Services;

use OpenEMR\Cqm\Qdm\AllergyIntolerance;
use OpenEMR\Cqm\Qdm\BaseTypes\DateTime;
use OpenEMR\Cqm\Qdm\BaseTypes\Interval;
use OpenEMR\Services\Qdm\Interfaces\QdmServiceInterface;
use OpenEMR\Services\Qdm\QdmRecord;

class AllergyIntoleranceService extends AbstractQdmService implements QdmServiceInterface
{
    public function getSqlStatement(): string
    {
        return "SELECT pid, begdate, enddate, `date`, diagnosis
                FROM lists
                WHERE type = 'allergy'
                AND " . self::countedListEntry('`lists`') . "
                ";
    }

    public function makeQdmModel(QdmRecord $recordObj): AllergyIntolerance
    {
        $record = $recordObj->getData();
        $id = parent::convertToObjectIdBSONFormat($recordObj->getEntityCount());
        $qdmModel = new AllergyIntolerance([
            '_id' => $id,
            'id' => $id,
            'authorDatetime' => new DateTime([
                'date' => $record['begdate']
            ]),
            'prevalencePeriod' => new Interval([
                'low' => $this->validDateOrNull($record['begdate']),
                'high' => $this->validDateOrNull($record['enddate']),
                'lowClosed' => (bool) $this->validDateOrNull($record['begdate']),
                // No end date means ongoing: in CQL a closed null end is unbounded, an open one unknown (#14526)
                'highClosed' => true
            ])
        ]);

        $codes = $this->explodeAndMakeCodeArray($record['diagnosis']);
        foreach ($codes as $code) {
            $qdmModel->addCode($code);
        }

        return $qdmModel;
    }
}
