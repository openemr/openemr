<?php

/**
 * The time a claim was generated, as the billing log shows it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use DateTimeImmutable;
use DateTimeZone;

final class ClaimLogTime
{
    /**
     * To the millisecond, since a batch generates several claims a second. In the site's time zone:
     * the shared clock can be created before globals.php sets it.
     */
    public static function format(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s.v');
    }
}
