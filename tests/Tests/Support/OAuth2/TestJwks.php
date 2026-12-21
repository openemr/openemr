<?php

/**
 * Facts about the test JWKS fixture that OAuth2 tests sign client assertions against.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Support\OAuth2;

final class TestJwks
{
    /**
     * The kid of the one key in tests/Tests/data/Unit/Common/Auth/Grant/jwk-public-valid.json,
     * which client assertions signed with openemr-rsa384-private.key must carry.
     */
    public const KID = '5c17409c-87f0-4713-814f-c864bfe876bc';
}
