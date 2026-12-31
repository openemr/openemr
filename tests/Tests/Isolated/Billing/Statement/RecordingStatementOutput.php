<?php

/**
 * Statement output that records what the run handler sends
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\Statement;

use OpenEMR\Billing\Statement\StatementOutput;

final class RecordingStatementOutput implements StatementOutput
{
    /** @var list<list<mixed>> */
    public array $calls = [];

    public bool $printWorks = true;

    public function download(string $batchFile): never
    {
        $this->calls[] = ['download', $batchFile];
        throw new DownloadSent();
    }

    public function downloadPdf(string $batchFile, ?array $onlyPatient): never
    {
        $this->calls[] = ['downloadPdf', $batchFile, $onlyPatient];
        throw new DownloadSent();
    }

    public function print(string $batchFile): bool
    {
        $this->calls[] = ['print', $batchFile];
        return $this->printWorks;
    }
}
