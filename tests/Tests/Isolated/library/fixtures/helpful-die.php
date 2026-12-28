<?php

/**
 * Child-process fixture for HelpfulDie(), which exits.
 *
 * Argument: the stored value of the `sql_string_no_show_screen` setting. Omit it to
 * leave the setting unset.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

// @codeCoverageIgnoreStart
// HelpfulDieTest runs this script in a child process, which coverage does
// not instrument, so none of its lines can register as hit.

// Keep library/sql.inc.php from connecting to a database: rector-bootstrap.php
// defines OPENEMR_STATIC_ANALYSIS. A define() here would change what PHPStan
// reports for library/sql.inc.php.
require_once dirname(__DIR__, 5) . '/rector-bootstrap.php';

require_once dirname(__DIR__, 5) . '/vendor/autoload.php';

// Keep the real xlt() response path without a translation lookup.
$GLOBALS['disable_translation'] = true;
if (isset($argv[1])) {
    $GLOBALS['sql_string_no_show_screen'] = $argv[1];
}

require_once dirname(__DIR__, 5) . '/library/sql.inc.php';

register_shutdown_function(static function (): void {
    echo PHP_EOL . 'status=' . http_response_code();
});

// HelpfulDie() logs the function that called it, so call it from one.
(static function (): void {
    HelpfulDie('query failed: SELECT <b>', 'Unknown column');
})();
// @codeCoverageIgnoreEnd
