<?php

/**
 * An audit sink that can hold events until flush.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

interface BatchSink extends SinkInterface
{
    /**
     * Writes events buffered by record().
     */
    public function flush(): void;

    /**
     * Logs committed events still buffered after a failed flush.
     */
    public function reportUnwrittenCommitted(\Throwable $failure): void;
}
