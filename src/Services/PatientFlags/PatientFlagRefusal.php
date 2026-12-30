<?php

/**
 * Why a change to a patient's flag was refused.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

enum PatientFlagRefusal
{
    /** The patient does not exist. */
    case PatientNotFound;
    /** The flag does not exist, is retired, or the user may not see it. */
    case FlagNotFound;
    /** The answer is not one of the flag's current answers. */
    case AnswerNotOffered;
    /** The flag needs a reason and none was given. */
    case ReasonRequired;
}
