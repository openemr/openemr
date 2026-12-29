<?php

/**
 * QDM Interval base type
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Cqm\Qdm\BaseTypes;

class Interval extends AbstractType
{
    /**
     * @var DateTime
     */
    public $low;

    /**
     * @var DateTime
     */
    public $high;

    /**
     * @var bool
     */
    public $lowClosed;

    /**
     * @var bool
     */
    public $highClosed;
}
