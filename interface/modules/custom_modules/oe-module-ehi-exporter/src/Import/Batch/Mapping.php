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
 * Which OpenEMR record a source row became.
 */
final readonly class Mapping
{
    /**
     * @param bool $created true when the import wrote the record, false when it matched an existing one
     */
    public function __construct(
        public int $batchId,
        public string $sourceSystem,
        public string $sourceTable,
        public string $sourceId,
        public string $targetTable,
        public int $targetId,
        public bool $created,
    ) {
    }
}
