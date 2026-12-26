<?php

/**
 * Answers whether an OIDC token was revoked before it expired.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Token;

interface TokenRevocationCheckerInterface
{
    /**
     * @param string $revocationKey a ValidatedToken's revocationKey
     */
    public function isRevoked(string $revocationKey): bool;
}
