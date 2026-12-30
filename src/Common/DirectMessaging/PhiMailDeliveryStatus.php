<?php

/**
 * Delivery status of a sent Direct message, as stored in direct_message_log.status.
 *
 * @package   OpenEMR
 * @author    EMR Direct <https://www.emrdirect.com/>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2013, 2021 EMR Direct <https://www.emrdirect.com/>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\DirectMessaging;

enum PhiMailDeliveryStatus: string
{
    case Dispatched = 'D';
    case Failed = 'F';
    case Unknown = 'U';

    /**
     * Map the status code of a STATUS reply. Codes other than dispatched and failed are Unknown.
     */
    public static function fromStatusCode(string $code): self
    {
        return match ($code) {
            'dispatched' => self::Dispatched,
            'failed' => self::Failed,
            default => self::Unknown,
        };
    }
}
