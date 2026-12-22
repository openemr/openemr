<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Smartcard;

enum CardLoginFailure
{
    case UnknownChallenge;
    case WrongUser;
    case Expired;
    case AlreadyUsed;
    case BadSignature;
    case WrongKey;
    case NoRegisteredKey;
}
