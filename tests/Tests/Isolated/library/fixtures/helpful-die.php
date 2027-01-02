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

// Collect the deprecation notice, as the application's error handler logs it. Printed
// at once, it would send the headers before HelpfulDie() sets the status.
$notices = [];
set_error_handler(static function (int $errno, string $message) use (&$notices): bool {
    $notices[] = $message;
    return true;
}, E_USER_DEPRECATED);

register_shutdown_function(static function () use (&$notices): void {
    $status = http_response_code();
    echo PHP_EOL . 'Notices: ' . implode('|', $notices) . PHP_EOL . 'status=' . $status;
});

// Delete this fixture and its test along with HelpfulDie(). Calling through reflection
// keeps the test of a deprecated function out of PHPStan's list of callers to migrate,
// and gives HelpfulDie() the calling function that it logs.
(new ReflectionFunction('HelpfulDie'))->invoke('query failed: SELECT <b>', 'Unknown column');
// @codeCoverageIgnoreEnd
