<?php

/**
 * Keeps whether import is turned on. No window means off.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Access;

interface ImportSwitchStore
{
    public function current(): ?ImportWindow;

    public function save(ImportWindow $window): void;

    public function clear(): void;
}
