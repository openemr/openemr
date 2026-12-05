<?php

/**
 * The cards core registers, for one patient page request. More join as the Dashboard's
 * other cards are converted.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards\Registry;

use Symfony\Component\HttpFoundation\Request;

final class CoreCards
{
    /**
     * @param string $csrfToken the session's CSRF token, for the Delete Patient link
     */
    public static function registry(DemographicsRecords $records, Request $request, string $csrfToken): PatientCardRegistry
    {
        return new PatientCardRegistry([
            new DemographicsCard($records),
            new BillingCard($records),
            new InsuranceCard($request),
            new PatientPortalCard(),
            new PhotosCard(),
            new MessagesCard(),
            new PatientRemindersCard(),
            new DisclosuresCard(),
            new AmendmentsCard(),
            new ErxCard(),
            new DeletePatientCard($csrfToken),
        ]);
    }
}
