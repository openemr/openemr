<?php

/**
 * Why a phiMail connection could not be opened, as the legacy C-codes that
 * users and the audit log see.
 *
 * @package   OpenEMR
 * @author    EMR Direct <https://www.emrdirect.com/>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2013, 2021 EMR Direct <https://www.emrdirect.com/>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\DirectMessaging;

enum PhiMailConnectionFailure: string
{
    case Disabled = 'C1';
    case InvalidAddress = 'C2';
    case Unreachable = 'C4';
    case HandshakeRejected = 'C5';
}
