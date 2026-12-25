<?php

/**
 * Rector test config for StrictBase64DecodeToConstantTimeRector
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Rector\Rules\StrictBase64DecodeToConstantTimeRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withRules([
        StrictBase64DecodeToConstantTimeRector::class,
    ]);
