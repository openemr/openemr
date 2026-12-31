<?php

/**
 * Fax SMS Module Member
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2023 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\FaxSMS\EtherFax;

use OpenEMR\Common\Utils\Json;

/**
 * OpenEMR\Modules\FaxSMS\EtherFax\FaxStatus class.
 */
class FaxStatus
{
    public $FaxResult;
    public $State;
    public $JobId;
    public $PagesDelivered;
    public $ConnectTime;
    public $ConnectSpeed;
    public $Tag;
    public $CompletedOn;
    public int $Result;
    public $Message;
    public $FaxImage;

    public function __construct()
    {
        $this->FaxResult = 0;
        $this->State = FaxState::IDLE->value;
        $this->PagesDelivered = 0;
        $this->ConnectTime = 0;
        $this->ConnectSpeed = 0;
    }

    /**
     * Parse an EtherFax status response. Return null when it isn't a JSON
     * object with a FaxResult, so a missing result never reads as the
     * constructor's default of 0 (Success).
     */
    public static function fromStatusResponse(string $json): ?self
    {
        try {
            $data = Json::decodeObjects($json);
        } catch (\JsonException) {
            return null;
        }
        if (!$data instanceof \stdClass || !property_exists($data, 'FaxResult')) {
            return null;
        }
        $status = new self();
        $status->set($data);
        return $status;
    }

    /**
     * @return void
     */
    public function set($data)
    {
        foreach ($data as $key => $value) {
            $this->{$key} = $value;
        }
    }
}
