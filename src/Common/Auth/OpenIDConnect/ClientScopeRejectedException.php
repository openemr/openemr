<?php

/**
 * Thrown when an administrator's edit to an OAuth2 client's scopes breaks a registration rule.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect;

final class ClientScopeRejectedException extends \DomainException
{
    public function __construct(
        public readonly ClientScopeRejection $rejection,
        public readonly string $scope,
    ) {
        parent::__construct('The client scope edit was refused');
    }
}
