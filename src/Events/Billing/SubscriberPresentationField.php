<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Billing;

enum SubscriberPresentationField
{
    case FirstName;
    case MiddleName;
    case LastName;
    case Street;
    case City;
    case Employer;
}
