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

/**
 * Backed because it is stored in ehi_import_batch.status.
 */
enum BatchStatus: string
{
    case Running = 'running';
    case Completed = 'completed';
    /** The import stopped on an error and its writes were rolled back */
    case Failed = 'failed';
    case RolledBack = 'rolled_back';
}
