<?php

/**
 * A claim a ClaimMapperInterface needs is missing or invalid.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Identity;

final class ClaimMappingException extends \RuntimeException
{
    public static function missingClaim(string $claimName): self
    {
        return new self('Required claim ' . $claimName . ' is missing or empty');
    }
}
