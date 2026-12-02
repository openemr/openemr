<?php

/**
 * An accepted edit to an OAuth2 client's scopes: the list before, the list after, and the difference.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect;

final readonly class ClientScopeChange
{
    /**
     * @param list<string> $previous
     * @param list<string> $scopes
     * @param list<string> $added
     * @param list<string> $removed
     */
    public function __construct(
        public array $previous,
        public array $scopes,
        public array $added,
        public array $removed,
    ) {
    }

    public function hasChanges(): bool
    {
        return $this->added !== [] || $this->removed !== [];
    }

    /**
     * A refresh grant reissues the scopes stored in the old refresh token without checking the
     * client's list again, so the client's tokens must be revoked for a removal to take effect.
     */
    public function requiresTokenRevocation(): bool
    {
        return $this->removed !== [];
    }
}
