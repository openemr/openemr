<?php

/**
 * Thrown at the end of a dry run to roll back its transaction while carrying
 * out what it would have written.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Pipeline;

use OpenEMR\Modules\EhiExporter\Import\Batch\BatchCounts;

/**
 * @internal only ImportRunner throws and catches it
 */
final class DryRunFinished extends \RuntimeException
{
    public function __construct(public readonly BatchCounts $counts)
    {
        parent::__construct('Dry run finished');
    }
}
