<?php

/**
 * Variant that throws OAuth2KeyException from setupOAuthKeys
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\RestControllers\Subscriber;

use OpenEMR\Common\Auth\OAuth2KeyException;
use OpenEMR\Common\Http\HttpRestRequest;

/**
 * Variant that throws OAuth2KeyException from setupOAuthKeys
 * to test the catch block in onKernelRequest.
 */
class ThrowingOAuthKeyListener extends TestableSiteSetupListener
{
    protected function setupOAuthKeys(mixed $globalsBag, HttpRestRequest $request): void
    {
        throw new OAuth2KeyException('Test key failure');
    }
}
