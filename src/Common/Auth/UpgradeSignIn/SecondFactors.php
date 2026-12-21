<?php

/**
 * The kinds of second factor a user has registered.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\UpgradeSignIn;

final readonly class SecondFactors
{
    public function __construct(
        public bool $totp,
        public bool $u2fKey,
    ) {
    }
}
