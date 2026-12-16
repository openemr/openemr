<?php

/**
 * Wires the Patient Flags card's form handler for its legacy entry point.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Controllers\Interface\PatientFile;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\PatientFlags\PatientFlagServiceFactory;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class PatientFlagsCardEntryPoint
{
    public function handle(Request $request): RedirectResponse
    {
        return (new PatientFlagsCardController(
            PatientFlagServiceFactory::forCurrentUser(),
            SessionWrapperFactory::getInstance()->getActiveSession(),
            ServiceContainer::getLogger(),
        ))->handle($request);
    }
}
