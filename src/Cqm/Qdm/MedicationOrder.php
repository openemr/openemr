<?php

declare(strict_types=1);

namespace OpenEMR\Cqm\Qdm;

/**
 * OpenEMR\Cqm\Qdm\MedicationOrder
 *
 * This is a class generated with Laminas\Code\Generator.
 *
 * @QDM Version 5.6
 * @author Ken Chapple <ken@mi-squared.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General
 * Public License 3
 */
class MedicationOrder extends QDMBaseType
{
    /**
     * @property BaseTypes\DateTime $authorDatetime
     */
    public $authorDatetime;

    /**
     * @property BaseTypes\Interval $relevantPeriod
     */
    public $relevantPeriod;

    /**
     * @property BaseTypes\Integer $refills
     */
    public $refills;

    /**
     * @property BaseTypes\Quantity $dosage
     */
    public $dosage;

    /**
     * @property BaseTypes\Quantity $supply
     */
    public $supply;

    /**
     * @property BaseTypes\Code $frequency
     */
    public $frequency;

    /**
     * @property BaseTypes\Integer $daysSupplied
     */
    public $daysSupplied;

    /**
     * @property BaseTypes\Code $route
     */
    public $route;

    /**
     * @property BaseTypes\Code $setting
     */
    public $setting;

    /**
     * @property BaseTypes\Code $reason
     */
    public $reason;

    /**
     * @property BaseTypes\Code $negationRationale
     */
    public $negationRationale;

    /**
     * @property BaseTypes\Any $prescriber
     */
    public $prescriber;

    /**
     * @property array $relatedTo
     */
    public $relatedTo = [

    ];

    /**
     * @property string $qdmTitle
     */
    public $qdmTitle = 'Medication, Order';

    /**
     * @property string $hqmfOid
     */
    public $hqmfOid = '2.16.840.1.113883.10.20.28.4.51';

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
    public $qdmStatus = 'order';

    public $_type = 'QDM::MedicationOrder';
}
