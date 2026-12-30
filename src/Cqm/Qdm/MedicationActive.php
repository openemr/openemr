<?php

declare(strict_types=1);

namespace OpenEMR\Cqm\Qdm;

/**
 * OpenEMR\Cqm\Qdm\MedicationActive
 *
 * This is a class generated with Laminas\Code\Generator.
 *
 * @QDM Version 5.6
 * @author Ken Chapple <ken@mi-squared.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General
 * Public License 3
 */
class MedicationActive extends QDMBaseType
{
    /**
     * @property BaseTypes\DateTime $relevantDatetime
     */
    public $relevantDatetime;

    /**
     * @property BaseTypes\Interval $relevantPeriod
     */
    public $relevantPeriod;

    /**
     * @property BaseTypes\Quantity $dosage
     */
    public $dosage;

    /**
     * @property BaseTypes\Code $frequency
     */
    public $frequency;

    /**
     * @property BaseTypes\Code $route
     */
    public $route;

    /**
     * @property BaseTypes\Any $recorder
     */
    public $recorder;

    /**
     * @property string $qdmTitle
     */
    public $qdmTitle = 'Medication, Active';

    /**
     * @property string $hqmfOid
     */
    public $hqmfOid = '2.16.840.1.113883.10.20.28.4.44';

    /**
     * @property string $qrdaOid
     */
    public $qrdaOid = '';

    /**
     * @property string $qdmCategory
     */
    public $qdmCategory = 'medication';

    /**
     * @property string $qdmStatus
     */
    public $qdmStatus = 'active';

    public $_type = 'QDM::MedicationActive';
}
