<?php

/**
 * What started a change to a patient's flag, stored in patient_flag_history.source.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

enum FlagChangeSource: string
{
    /** A user chose the answer, on the Patient Flags card or elsewhere. */
    case Staff = 'staff';
    /** A rule set the answer. */
    case Rule = 'rule';
    /** An accepted questionnaire response set the answer; the change's source id is the response's id. */
    case Questionnaire = 'questionnaire';
}
