<?php

/**
 * How serious a reported sqruff finding is
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\SqlLint;

/**
 * The values are the GitHub workflow command names, which the text format reuses.
 */
enum Severity: string
{
    case Error = 'error';
    case Warning = 'warning';
}
