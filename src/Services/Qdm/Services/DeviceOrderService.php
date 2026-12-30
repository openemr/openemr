<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Qdm\Services;

use OpenEMR\Cqm\Qdm\DeviceOrder;
use OpenEMR\Services\Qdm\Interfaces\QdmServiceInterface;

class DeviceOrderService extends AbstractCarePlanService implements QdmServiceInterface
{
    public function getCarePlanType(): string
    {
        return parent::CARE_PLAN_TYPE_DEVICE_ORDER;
    }

    public function getModelClass(): string
    {
        return DeviceOrder::class;
    }
}
