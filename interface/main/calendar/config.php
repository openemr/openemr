<?php

/**
 * PostNuke system configuration
 *
 * - dbtype: type of database, currently only mysqli
 * - system: 0 for Unix/Linux, 1 for Windows
 * - prefix: prefix of the PostNuke and PostCalendar table names
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   http://www.gnu.org/copyleft/gpl.html GNU General Public License 2 or later
 */

// collect the adodb libraries to support mysqli_mod that is needed for mysql ssl support
require_once(__DIR__ . "/../../../vendor/adodb/adodb-php/adodb.inc.php");
require_once(__DIR__ . "/../../../vendor/adodb/adodb-php/drivers/adodb-mysqli.inc.php");

// ---------------------------------------

$pnconfig['modname'] = "PostCalendar";
$pnconfig['startpage'] = "PostCalendar";
$pnconfig['dbtype'] = 'mysqli';
$pnconfig['dbtabletype'] = 'MyISAM';
$pnconfig['system'] = '0';
$pnconfig['prefix'] = 'openemr';

// ----------------------------------------------------------------------
// Make config file backwards compatible (deprecated)
// ----------------------------------------------------------------------
extract($pnconfig, EXTR_OVERWRITE);
