<?php

/**
 * A column of the Collections Report CSV export.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

enum CollectionsReportCsvColumn
{
    case Insurance;
    case Name;
    case Ssn;
    case Dob;
    case Pubpid;
    case Policy;
    case GroupNumber;
    case Phone;
    case City;
    case PrimaryInsurance;
    case Invoice;
    case Dos;
    case Referrer;
    case Provider;
    case Charge;
    case Adjust;
    case Paid;
    case Balance;
    case AgingDays;
    case Error;
}
