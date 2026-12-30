<?php

declare(strict_types=1);

namespace OpenEMR\Cqm\Qdm;

/**
 * OpenEMR\Cqm\Qdm\ProcedurePerformed
 *
 * This is a class generated with Laminas\Code\Generator.
 *
 * @QDM Version 5.6
 * @author Ken Chapple <ken@mi-squared.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General
 * Public License 3
 */
class ProcedurePerformed extends QDMBaseType
{
    /**
     * @property BaseTypes\DateTime $authorDatetime
     */
    public $authorDatetime;

    /**
     * @property BaseTypes\DateTime $relevantDatetime
     */
    public $relevantDatetime;

    /**
     * @property BaseTypes\Interval $relevantPeriod
     */
    public $relevantPeriod;

    /**
     * @property BaseTypes\Code $reason
     */
    public $reason;

    /**
     * @property BaseTypes\Code $method
     */
    public $method;

    /**
     * @property BaseTypes\Any $result
     */
    public $result;

    /**
     * @property BaseTypes\Code $status
     */
    public $status;

    /**
     * @property BaseTypes\Code $anatomicalLocationSite
     */
    public $anatomicalLocationSite;

    /**
     * @property BaseTypes\Integer $rank
     */
    public $rank;

    /**
     * @property BaseTypes\DateTime $incisionDatetime
     */
    public $incisionDatetime;

    /**
     * @property BaseTypes\Code $negationRationale
     */
    public $negationRationale;

    /**
     * @property array $components
     */
    public $components = [

    ];

    /**
     * @property BaseTypes\Any $performer
     */
    public $performer;

    /**
     * @property array $relatedTo
     */
    public $relatedTo = [

    ];

    /**
     * @property string $qdmTitle
     */
    public $qdmTitle = 'Procedure, Performed';

    /**
     * @property string $hqmfOid
     */
    public $hqmfOid = '2.16.840.1.113883.10.20.28.4.67';

    /**
     * @property string $qrdaOid
     */
    public $qrdaOid = '';

    /**
     * @property string $qdmCategory
     */
    public $qdmCategory = 'procedure';

    /**
     * @property string $qdmStatus
     */
    public $qdmStatus = 'performed';

    public $_type = 'QDM::ProcedurePerformed';
}
