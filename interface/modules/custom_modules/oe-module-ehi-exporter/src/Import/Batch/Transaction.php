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

interface Transaction
{
    /**
     * Runs $action in one transaction: committed if it returns, rolled back if it throws.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     */
    public function run(callable $action): mixed;
}
