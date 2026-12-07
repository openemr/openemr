<?php

/**
 * The table importers this version has, in the order tables must be imported
 * so that a table's references are mapped before it is.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Importer;

use OpenEMR\Modules\EhiExporter\Import\Pipeline\TableImporter;

final class Importers
{
    /**
     * @return array<string, TableImporter> by EHI table, in import order
     */
    public static function all(): array
    {
        $importers = [
            new InsuranceCompanyImporter(new DatabaseInsuranceCompanyGateway()),
        ];
        $byTable = [];
        foreach ($importers as $importer) {
            $byTable[$importer->table()] = $importer;
        }
        return $byTable;
    }
}
