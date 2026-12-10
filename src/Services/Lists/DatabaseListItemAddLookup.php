<?php

/**
 * Answers the list item add policy's questions from the layout table and the ACL system.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Lists;

use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;

final readonly class DatabaseListItemAddLookup implements ListItemAddLookup
{
    public function layoutHasField(int $dataType, ?string $listId = null): bool
    {
        $sql = 'SELECT 1 AS found FROM layout_options WHERE data_type = ? AND uor > 0';
        $binds = [$dataType];
        if ($listId !== null) {
            $sql .= ' AND list_id = ?';
            $binds[] = $listId;
        }
        return QueryUtils::fetchRecords($sql . ' LIMIT 1', $binds) !== [];
    }

    public function listAcoExists(string $listId): bool
    {
        return AclExtended::acoExist('lists', $listId) === true;
    }

    public function userHasListAco(string $aco): bool
    {
        return AclMain::aclCheckCore('lists', $aco);
    }

    public function userIsSuperuser(): bool
    {
        return AclMain::aclCheckCore('admin', 'super');
    }
}
