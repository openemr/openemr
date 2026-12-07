<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Batch;

use OpenEMR\Common\Database\QueryUtils;

final readonly class DatabaseTransaction implements Transaction
{
    /**
     * Uses an outer transaction, so the transactions the services start join
     * this one instead of committing it part way through.
     */
    public function run(callable $action): mixed
    {
        return QueryUtils::inOuterTransaction($action);
    }
}
