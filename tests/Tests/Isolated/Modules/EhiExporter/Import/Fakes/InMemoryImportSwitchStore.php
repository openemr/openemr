<?php

/**
 * Keeps the import switch in memory for tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\EhiExporter\Import\Fakes;

use OpenEMR\Modules\EhiExporter\Import\Access\ImportSwitchStore;
use OpenEMR\Modules\EhiExporter\Import\Access\ImportWindow;

final class InMemoryImportSwitchStore implements ImportSwitchStore
{
    public ?ImportWindow $window = null;

    public function current(): ?ImportWindow
    {
        return $this->window;
    }

    public function save(ImportWindow $window): void
    {
        $this->window = $window;
    }

    public function clear(): void
    {
        $this->window = null;
    }
}
