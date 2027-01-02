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

final readonly class BatchCounts
{
    public function __construct(
        public int $read = 0,
        public int $inserted = 0,
        public int $linked = 0,
        public int $skipped = 0,
    ) {
    }

    public function add(self $other): self
    {
        return new self(
            $this->read + $other->read,
            $this->inserted + $other->inserted,
            $this->linked + $other->linked,
            $this->skipped + $other->skipped,
        );
    }
}
