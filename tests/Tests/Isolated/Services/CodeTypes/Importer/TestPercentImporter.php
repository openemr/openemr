<?php

/**
 * Percent-delimited importer for the base code type importer tests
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

class TestPercentImporter extends BaseCodeTypeImporter
{
    public function getCodeType(): string
    {
        return 'TEST-PERCENT';
    }

    public function getDelimiter(): string
    {
        return '%';
    }

    public function getMappingForFile(mixed $file): array
    {
        return ['code' => 0, 'code_text' => 1, 'code_text_short' => 1];
    }
}
