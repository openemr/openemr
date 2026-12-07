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

use OpenEMR\Modules\EhiExporter\Import\Source\SourceFormat;

/**
 * What is known about a batch when it starts.
 */
final readonly class NewBatch
{
    public function __construct(
        public SourceFormat $format,
        public string $sourceSystem,
        public string $sourcePath,
        public string $sourceHash,
        public int $userId,
    ) {
    }
}
