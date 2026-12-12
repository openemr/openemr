<?php

/**
 * Builds the PatientFlagService for the logged-in user, for the entry points that have no
 * container to ask.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEGlobalsBag;

final class PatientFlagServiceFactory
{
    public static function forCurrentUser(): PatientFlagService
    {
        return new PatientFlagService(
            new PatientFlagDefinitionService(),
            new AclFlagAccess(),
            ServiceContainer::getClock(),
            OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher(),
        );
    }
}
