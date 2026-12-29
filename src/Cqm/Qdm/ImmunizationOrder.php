<?php

declare(strict_types=1);

namespace OpenEMR\Cqm\Qdm;

/**
 * OpenEMR\Cqm\Qdm\ImmunizationOrder
 *
 * This is a class generated with Laminas\Code\Generator.
 *
 * @QDM Version 5.6
 * @author Ken Chapple <ken@mi-squared.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General
 * Public License 3
 */
class ImmunizationOrder extends QDMBaseType
{
    /**
     * @property BaseTypes\DateTime $activeDatetime
     */
    public $activeDatetime;

    /**
     * @property BaseTypes\DateTime $authorDatetime
     */
    public $authorDatetime;

    /**
     * @property BaseTypes\Quantity $dosage
     */
    public $dosage;

    /**
     * @property BaseTypes\Quantity $supply
     */
    public $supply;

    /**
     * @property BaseTypes\Code $reason
     */
    public $reason;

    /**
     * @property BaseTypes\Code $route
     */
    public $route;

    /**
     * @property BaseTypes\Code $negationRationale
     */
    public $negationRationale;

    /**
     * @property BaseTypes\Any $requester
     */
    public $requester;

    /**
     * @property string $qdmTitle
     */
    public $qdmTitle = 'Immunization, Order';

    /**
     * @property string $hqmfOid
     */
    public $hqmfOid = '2.16.840.1.113883.10.20.28.4.113';

    /**
     * @property string $qrdaOid
     */
    public $qrdaOid = '';

    /**
     * @property string $qdmCategory
     */
    public $qdmCategory = 'immunization';

    /**
     * @property string $qdmStatus
     */
    public $qdmStatus = 'order';

    public $_type = 'QDM::ImmunizationOrder';
}
