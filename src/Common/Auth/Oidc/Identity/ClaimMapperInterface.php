<?php

/**
 * Maps the claims of a validated OIDC ID token to a NormalizedIdentity.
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

interface ClaimMapperInterface
{
    /**
     * @param array<string, mixed> $claims
     * @throws ClaimMappingException when a required claim is missing or invalid
     */
    public function map(array $claims): NormalizedIdentity;

    /**
     * Whether map() can handle these claims, judged from provider markers
     * (such as GCIP's firebase claim) without validating them.
     *
     * @param array<string, mixed> $claims
     */
    public function supports(array $claims): bool;
}
