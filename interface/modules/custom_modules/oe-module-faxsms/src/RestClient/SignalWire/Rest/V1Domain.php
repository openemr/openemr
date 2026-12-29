<?php

/**
 * Version wrapper: exposes ->faxes (mirrors the legacy ->fax->v1->faxes path).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS\RestClient\SignalWire\Rest;

/**
 * Version wrapper: exposes ->faxes (mirrors the legacy ->fax->v1->faxes path).
 */
final class V1Domain
{
    public FaxList $faxes;

    public function __construct(Transport $transport)
    {
        $this->faxes = new FaxList($transport);
    }
}
