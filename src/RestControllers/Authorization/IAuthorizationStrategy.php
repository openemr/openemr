<?php

/**
 * Strategy for authorizing an API request
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2025 Stephen Nielson <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\RestControllers\Authorization;

use OpenEMR\Common\Http\HttpRestRequest;

// TODO: @adunsulag look at renaming this to be IAuthenticationStrategy or similar, as this is more about authentication than authorization.
interface IAuthorizationStrategy
{
    /**
     * Determines if the request should be processed by this authorization strategy.
     *
     * @param HttpRestRequest $request
     * @return bool
     */
    public function shouldProcessRequest(HttpRestRequest $request): bool;

    /**
     * Authorizes the request based on the strategy's rules.
     *
     * @param HttpRestRequest $request
     * @return bool
     */
    public function authorizeRequest(HttpRestRequest $request): bool;
}
