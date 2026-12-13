<?php

/**
 * PatientSessionUtil refactored from pid.inc.php handles clearing and setting the session for a patient.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Session;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Tabs\PatientTabs\PatientNotViewable;
use OpenEMR\Tabs\PatientTabs\PatientTabLimitReached;
use OpenEMR\Tabs\PatientTabs\PatientTabLimitResponse;
use OpenEMR\Tabs\PatientTabs\PatientTabService;
use Symfony\Component\HttpFoundation\Request;

class PatientSessionUtil
{
    /**
     * Read the active patient ID from the session, normalized to int.
     *
     * Mirrors `interface/globals.php`: missing or non-numeric pid collapses
     * to 0, signalling "no patient context".
     */
    public static function getPid(): int
    {
        $raw = SessionWrapperFactory::getInstance()->getActiveSession()->get('pid');
        return is_numeric($raw) ? (int) $raw : 0;
    }

    /**
     * Read the active user's "authorized" flag from the session, normalized
     * to int. Mirrors `interface/globals.php`: empty/missing collapses to 0.
     */
    public static function getUserAuthorized(): int
    {
        $raw = SessionWrapperFactory::getInstance()->getActiveSession()->get('userauthorized');
        return is_numeric($raw) ? (int) $raw : 0;
    }

    /**
     * Whether a link to $requestedPid (and $requestedEncounter, null when the
     * page does not set one) may change the active chart. Re-opening the
     * current patient and encounter is always allowed; a switch needs the
     * session's CSRF token. setencounter(0) opens today's encounter, so a
     * zero or negative encounter always counts as a switch.
     */
    public static function mayLinkSwitchContext(int $requestedPid, ?int $requestedEncounter, mixed $csrfToken): bool
    {
        $sameChart = $requestedPid === self::getPid()
            && (
                $requestedEncounter === null
                || ($requestedEncounter > 0 && $requestedEncounter === EncounterSessionUtil::getEncounter())
            );
        if ($sameChart) {
            return true;
        }
        return is_string($csrfToken)
            && CsrfUtils::verifyCsrfToken($csrfToken, SessionWrapperFactory::getInstance()->getActiveSession());
    }

    /**
     * End the request with a 403 when a GET link would switch the active
     * patient or encounter without a valid `csrf_token_form`, so a link or
     * image on another site cannot change whose chart the user is in.
     */
    public static function requireCsrfForLinkSwitch(Request $request, int $requestedPid, ?int $requestedEncounter = null): void
    {
        // Read the raw value: InputBag::get() throws on an array, which
        // would skip both the 403 and the no-token reopen of the current chart.
        $token = $request->query->all()['csrf_token_form'] ?? null;
        if (!self::mayLinkSwitchContext($requestedPid, $requestedEncounter, $token)) {
            CsrfUtils::csrfNotVerified();
        }
    }

    public static function setPid($new_pid)
    {
        global $pid, $encounter;

        $session = SessionWrapperFactory::getInstance()->getActiveSession();

        // Escape $new_pid by forcing it to an integer to protect from sql injection
        $new_pid_int = intval($new_pid);
        // If the $new_pid was not an integer, then send an error to error log
        if (!is_numeric($new_pid)) {
            error_log("Critical OpenEMR Error: Attempt to set pid to following non-integer value was denied: " . errorLogEscape($new_pid), 0);
            error_log("Requested pid " . errorLogEscape($new_pid), 0);
            error_log("Returned pid " . errorLogEscape($new_pid_int), 0);
        }

        $sessionPid = $session->get('pid', null);

        // The open patient tabs follow the main pid. The tab list, the session's pid and
        // that patient's encounter are written together; with a session handler that locks, a
        // tab switch can't land between them. At the max the change is refused and nothing changes.
        // A patient the user may not view (the dashboard's patient check) gets no tab and is
        // not set, whichever page asked.
        try {
            $tabs = PatientTabService::forCurrentSite()->followMainPid($new_pid_int);
        } catch (PatientTabLimitReached $limit) {
            $tabs = $limit->max;
        } catch (PatientNotViewable) {
            $tabs = false;
        }
        if ($tabs === false) {
            AccessDeniedHelper::deny('setPid: the patient check refused this patient');
        }
        if (is_int($tabs)) {
            PatientTabLimitResponse::create(CurrentRequest::get(), $tabs, ServiceContainer::getTwig())->send();
            exit;
        }

        // A patient who already had a tab is back on the encounter that tab kept, so its
        // open encounter pages still save; a newly opened patient starts with none.
        if ($sessionPid === null || $pid != $new_pid_int || $pid != $sessionPid) {
            $active = $tabs->active();
            $encounter = $active !== null && $active->pid === $new_pid_int ? $active->encounter : 0;
        }

        // unset therapy_group session when set session for patient
        if ($sessionPid !== null && ($sessionPid != 0) && $session->get('therapy_group') !== null) {
            SessionUtil::setUnsetSession([], ['therapy_group']);
        }

        $pid = $new_pid_int;
        EventAuditLogger::getInstance()->newEvent("view", $session->get("authUser"), $session->get("authProvider"), 1, '', $pid);
    }
}
