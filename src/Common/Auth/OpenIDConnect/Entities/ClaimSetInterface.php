<?php

/**
 * Contract for objects that expose an OpenID Connect claim set.
 *
 * Ported from steverhoades/oauth2-openid-connect-server v3.0.1 (MIT License),
 * originally authored by Steve Rhoades. Full MIT permission notice preserved
 * at src/Common/Auth/OpenIDConnect/LICENSE.steverhoades-oauth2-openid-connect-server.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://github.com/steverhoades/oauth2-openid-connect-server
 * @author    Steve Rhoades <sedonami@gmail.com>
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @copyright Copyright (c) 2018 Steve Rhoades <sedonami@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://opensource.org/licenses/MIT MIT
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect\Entities;

interface ClaimSetInterface
{
    /**
     * @return array<array-key, mixed>
     */
    public function getClaims(): array;
}
