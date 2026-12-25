<?php

/**
 * Resolves the --user option to an active administrator, so every batch is
 * attributed to a real account that is allowed to import.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Command;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportException;

final readonly class AdminUsers
{
    /**
     * @return int the user's id
     * @throws ImportException when the user is unknown, inactive or not a superuser
     */
    public function idOf(string $username): int
    {
        if ($username === '') {
            throw new ImportException('Give the OpenEMR user to import as with --user');
        }
        $id = QueryUtils::fetchSingleValue(
            'SELECT id FROM users WHERE username = ? AND active = 1',
            'id',
            [$username]
        );
        if (!is_numeric($id)) {
            throw new ImportException('There is no active OpenEMR user ' . $username);
        }
        if (!AclMain::aclCheckCore('admin', 'super', $username)) {
            throw new ImportException('User ' . $username . ' is not an administrator (admin/super)');
        }
        return (int) $id;
    }
}
