<?php

/**
 * Validates target layout/group destinations for layout field copy actions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use Closure;
use OpenEMR\Common\Database\QueryUtils;

final class LayoutDestinationValidator
{
    /** @var Closure(string, string): bool */
    private readonly Closure $groupExists;

    /**
     * @param (Closure(string, string): bool)|null $groupExists
     */
    public function __construct(?Closure $groupExists = null)
    {
        $this->groupExists = $groupExists ?? static fn (string $layoutId, string $groupId): bool => is_array(
            QueryUtils::querySingleRow(
                'SELECT 1 AS ok FROM layout_group_properties WHERE grp_form_id = ? AND grp_group_id = ?',
                [$layoutId, $groupId]
            )
        );
    }

    /**
     * @param array<string, mixed> $allowedLayouts
     */
    public function hasValidTargetGroup(string $targetLayout, string $targetGroup, array $allowedLayouts): bool
    {
        if ($targetLayout === '' || $targetGroup === '' || !isset($allowedLayouts[$targetLayout])) {
            return false;
        }

        return ($this->groupExists)($targetLayout, $targetGroup);
    }
}
