<?php

/**
 * Patient finder popup, called when adding/editing a calendar event and from other patient pickers.
 * It also answers the live patient search (PatientLookupEndpoint) of the popup and the
 * appointment dialog's Patient box.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2005-2007 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once('../../globals.php');

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Patient\Lookup\PatientLookup;
use OpenEMR\Patient\Lookup\PatientLookupEndpoint;
use OpenEMR\Patient\Lookup\PatientLookupRestriction;
use OpenEMR\Services\PatientFinder\PatientFinderQueryBuilder;

// The search returns patient demographics, so it takes the demographics permission.
if (!AclMain::aclCheckCore('patients', 'demo')) {
    AccessDeniedHelper::denyWithTemplate('find_patient_popup.php: patients/demo required', xl('Patient Finder'));
}

$request = CurrentRequest::get();
$session = SessionWrapperFactory::getInstance()->getActiveSession();
$globals = OEGlobalsBag::getInstance();

if ($request->request->has(PatientLookupEndpoint::FIELD)) {
    $authUser = $session->get('authUser');
    (new PatientLookupEndpoint(
        new PatientLookup(
            $globals->getKernel()->getEventDispatcher(),
            new PatientFinderQueryBuilder(),
            PatientLookupRestriction::fromSettings(
                $globals->getString('pt_restrict_field'),
                $globals->getBoolean('pt_restrict_admin'),
                $globals->getBoolean('pt_restrict_by_id'),
                is_string($authUser) ? $authUser : '',
                static fn(string $field): string => escape_sql_column_name($field, ['patient_data'], false, true),
            ),
            QueryUtils::fetchRecords(...),
        ),
        static fn(string $token): bool => CsrfUtils::verifyCsrfToken($token, $session),
        static function (string $date): string {
            $shown = oeFormatShortDate($date);
            return is_string($shown) ? $shown : $date;
        },
    ))->respond($request)->send();
    exit();
}

echo ServiceContainer::getTwig()->render('patient/find_patient_popup.html.twig', [
    'webroot' => $globals->getWebRoot(),
    'csrfToken' => CsrfUtils::collectCsrfToken($session),
    'assetVersion' => $globals->getString('v_js_includes'),
    // ViSolve: the "add a new patient" link asks the opener to add one (res=noresult).
    'noResult' => $request->query->has('res'),
    // VicarePlus: pflag hides the link.
    'canAddPatient' => !$request->query->has('pflag') && AclMain::aclCheckCore('patients', 'demo', '', ['write', 'addonly']),
]);
