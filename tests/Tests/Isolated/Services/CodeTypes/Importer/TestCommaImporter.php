<?php

/**
 * Minimal importer exercising the inherited defaults, with the opened handle exposed so tests can
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2026 Open Plan IT Ltd. <support@openplanit.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\CodeTypes\Importer;

use OpenEMR\Services\CodeTypes\Importer\BaseCodeTypeImporter;

/**
 * Minimal importer exercising the inherited defaults, with the opened handle exposed so tests can
 * assert it was closed.
 */
class TestCommaImporter extends BaseCodeTypeImporter
{
    /** @var resource|null */
    public mixed $openedHandle = null;

    public function getCodeType(): string
    {
        return 'TEST-COMMA';
    }

    public function openFile(string $filePath): mixed
    {
        return $this->openedHandle = parent::openFile($filePath);
    }
}
