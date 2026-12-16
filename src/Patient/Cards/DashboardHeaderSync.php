<?php

/**
 * What the patient dashboard does to the main window's patient header when it loads.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards;

use Symfony\Component\HttpFoundation\Request;

enum DashboardHeaderSync
{
    /** The header already shows the dashboard's patient. */
    case Keep;

    /** A link opened the patient (set_pid): show it in the header. */
    case ShowOpenedPatient;

    /**
     * A flag change was refused because another window opened a different patient in this
     * login: show that patient in the header, with the encounter it has open.
     */
    case ShowReplacingPatient;

    /**
     * A flag change was refused and, by the time the dashboard reloaded, no patient was open in
     * this login: the header shows no patient and the user goes back to patient selection.
     */
    case ClearPatient;

    /**
     * @param int $sessionPid the patient open in this login, 0 when none is
     */
    public static function forDashboard(Request $request, int $sessionPid): self
    {
        if ($request->query->has('set_pid')) {
            return self::ShowOpenedPatient;
        }
        if ($request->query->getString(PatientFlagsViewCard::QUERY_ERROR) !== PatientFlagsViewCard::ERROR_PATIENT_CHANGED) {
            return self::Keep;
        }
        return $sessionPid > 0 ? self::ShowReplacingPatient : self::ClearPatient;
    }

    /** Whether the header is given the session's patient and its encounter list. */
    public function showsPatient(): bool
    {
        return match ($this) {
            self::ShowOpenedPatient, self::ShowReplacingPatient => true,
            self::Keep, self::ClearPatient => false,
        };
    }
}
