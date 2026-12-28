<?php

/**
 * Why a change to a flag definition or answer was refused. The admin screen shows each as a
 * translated sentence; the reason never travels as exception text.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

enum FlagChangeRefusal
{
    case TitleRequired;
    case TitleTooLong;
    case AbbreviationRequired;
    case AbbreviationTooLong;
    case CodeIncomplete;
    case CodeTooLong;
    case CodeInUse;
    case AccessControlInvalid;
    case ValidForDaysInvalid;
    case SeqInvalid;
    case ActionTextTooLong;
    case BadgeStyleRequired;
    case OptionCodeInUse;
    case DefinitionNotFound;
    case OptionNotFound;
    case DefinitionInUse;
    case OptionInUse;
}
