<?php

/**
 * Facts the list item add policy needs about layouts and the signed-in user's permissions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Lists;

interface ListItemAddLookup
{
    /**
     * Whether an active layout field of this data type exists, using this list when one is given.
     */
    public function layoutHasField(int $dataType, ?string $listId = null): bool;

    /**
     * Whether a list-specific ACO (lists/<list id>) is defined.
     */
    public function listAcoExists(string $listId): bool;

    /**
     * Whether the signed-in user holds the lists/<aco> permission.
     */
    public function userHasListAco(string $aco): bool;

    /**
     * Whether the signed-in user is an administrator (admin/super).
     */
    public function userIsSuperuser(): bool;
}
