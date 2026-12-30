<?php

/**
 * Registers the autoloader that keeps renamed classes reachable by their old names.
 *
 * Composer loads this file with the autoloader, so the old names work from every
 * entry point and module. See LegacyClassNames for the list.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\BC\LegacyClassNames;

LegacyClassNames::register();
