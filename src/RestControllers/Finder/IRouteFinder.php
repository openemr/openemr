<?php

/**
 * Finds the routes for an API request
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2025 Stephen Nielson <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\RestControllers\Finder;

use OpenEMR\Common\Http\HttpRestRequest;

interface IRouteFinder
{
    /**
     * Finds routes based on the provided HTTP request.
     *
     * @param HttpRestRequest $request
     * @return array
     */
    public function find(HttpRestRequest $request): array;
}
