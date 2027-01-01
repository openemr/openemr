<?php

/**
 * datetimepickerSupport() version for smarty templates
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2017 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * Smarty {datetimepickerSupport} function plugin.
 *
 * Type:     function<br />
 * Name:     datetimepickerSupport<br />
 * Purpose:  datetimepickerSupport in OpenEMR - Smarty templates<br />
 *
 * Examples:
 *
 * {datetimepickerSupport}
 * {datetimepickerSupport picker="time" seconds="show" input="format"}
 *
 * @param array $params
 * @param Smarty $smarty
 */

use OpenEMR\Core\OEGlobalsBag;

function smarty_function_datetimepickerSupport($params, &$smarty): void
{
    if (!empty($params['picker']) && $params['picker'] == 'time') {
        echo "$('.datetimepicker').datetimepicker({ ";
        $datetimepicker_timepicker = true;
    } else {
        echo "$('.datepicker').datetimepicker({";
        $datetimepicker_timepicker = false;
    }

    $datetimepicker_showseconds = !empty($params['seconds']) && $params['seconds'] == 'show';

    $datetimepicker_formatInput = !empty($params['input']) && $params['input'] == 'format';

    require(OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php');

    echo " });";

    return;
}
