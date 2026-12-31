<?php

/**
 * Stubs out the only database access that precedes the replace-mode DELETE, so a test can pin the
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
 * Stubs out the only database access that precedes the replace-mode DELETE, so a test can pin the
 * order of "parse the file" against "delete the existing code set".
 */
class TestImporterWithStubbedCodeType extends BaseCodeTypeImporter
{
    public function getCodeType(): string
    {
        return 'TEST-STUBBED';
    }

    protected function resolveCodeTypeId(string $codeTypeKey): int
    {
        return 1;
    }
}
