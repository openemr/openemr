<?php

/**
 * Counts how often X12File reads each file, that is how often it parses it.
 * Load only in a separate test process.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\EdiHistory;

function file_get_contents(string $filename): string|false
{
    $reads = is_array($GLOBALS['x12Reads'] ?? null) ? $GLOBALS['x12Reads'] : [];
    $name = basename($filename);
    $reads[$name] = (is_int($reads[$name] ?? null) ? $reads[$name] : 0) + 1;
    $GLOBALS['x12Reads'] = $reads;

    return \file_get_contents($filename);
}
