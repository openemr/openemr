<?php

/**
 * Fax domain wrapper: exposes ->v1.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS\RestClient\SignalWire\Rest;

/**
 * Fax domain wrapper: exposes ->v1.
 */
final class FaxDomain
{
    public V1Domain $v1;

    public function __construct(Transport $transport)
    {
        $this->v1 = new V1Domain($transport);
    }
}
