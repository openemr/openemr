<?php

/**
 * Determine which Clinical report sort options were submitted.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Reports;

use OpenEMR\Common\Http\HttpRestRequest;

final class ClinicalReportSortOptions
{
    /**
     * @return list<array-key>
     */
    public static function selectedFields(HttpRestRequest $request): array
    {
        return array_keys(array_filter($request->request->all()));
    }
}
