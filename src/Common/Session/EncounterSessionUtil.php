<?php

/**
 * EncounterSessionUtil refactored from encounter.inc.php handles setting the encounter in the session
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    <Unknown> Authorship was not listed in encounter.inc.php
 * @author    Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Session;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\FormService;
use OpenEMR\Tabs\PatientTabs\EncounterNotForPatient;
use OpenEMR\Tabs\PatientTabs\PatientChangedDuringRequest;
use OpenEMR\Tabs\PatientTabs\PatientTabGuard;
use OpenEMR\Tabs\PatientTabs\PatientTabService;

class EncounterSessionUtil
{
    /**
     * Read the active encounter from the session, normalized to int.
     *
     * Mirrors `interface/globals.php`: an unset, empty, or "0" encounter
     * collapses to 0 — callers rely on that to mean "no current encounter".
     */
    public static function getEncounter(): int
    {
        $raw = SessionWrapperFactory::getInstance()->getActiveSession()->get('encounter');
        return is_numeric($raw) ? (int) $raw : 0;
    }

    public static function setEncounter(string $enc): int
    {
        global $encounter;
        global $pid;
        global $attendant_type;

        $formsService = new FormService();

        $session = SessionWrapperFactory::getInstance()->getActiveSession();

        $attendant_id = $attendant_type === 'pid' ? $pid : $session->get('therapy_group');

        // Forcing enc through an integer to protect from sql injection
        $enc = (string) intval($enc);
        if ($enc === "0") {
            $enc = date("Ymd");
            $return_val = $formsService->getFormByEncounter($attendant_id, $enc)
                ? 1 // there is an encounter entered for today
                : 0;
        }

        // The session's encounter and the active patient tab's are written together, and only
        // while the session's patient is still this request's: a patient switch made while the
        // request ran, or another patient's encounter, is refused instead of mixing patients.
        // (The patient-switch check holds only with a session handler that locks; see
        // PatientTabService::setMainEncounter().)
        $requestPid = is_numeric($pid) ? (int) $pid : 0;
        $patientChanged = false;
        try {
            PatientTabService::forCurrentSite()->setMainEncounter($requestPid, $enc);
        } catch (EncounterNotForPatient) {
            AccessDeniedHelper::deny('setEncounter: the encounter belongs to another patient');
        } catch (PatientChangedDuringRequest) {
            $patientChanged = true;
        }
        if ($patientChanged) {
            $request = CurrentRequest::get();
            (new PatientTabGuard(ServiceContainer::getTwig()))->refusedTab(
                $request,
                PatientTabGuard::requestTab($request) ?? '',
                xl('This page belongs to another open patient. Switch to that patient to continue.'),
            )->send();
            exit;
        }
        $encounter = $enc;

        // returns 1 on successful global set, or 0 if there was no
        // current encounter, signifying that the interface should load
        // the screen for a new encounter
        return $return_val ?? 1;
    }
}
