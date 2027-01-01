<?php

/**
 * Constants and functions the PostCalendar user and admin APIs share
 *
 * Part of PostCalendar, an events calendar module for PostNuke.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    The PostCalendar Team
 * @copyright Copyright (c) 2002 The PostCalendar Team <http://postcalendar.tv>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU General Public License 2 or later
 */

use OpenEMR\Common\Session\SessionWrapperFactory;

//=================================================================
//  define constants used to make the code more readable
//=================================================================
define('_IS_SUNDAY', 0);
define('_IS_MONDAY', 1);
define('_IS_SATURDAY', 6);
// $event_repeat
define('NO_REPEAT', 0);
define('REPEAT', 1);
define('REPEAT_ON', 2);
define('REPEAT_DAYS', 3);
// $event_repeat_freq
define('REPEAT_EVERY', 1);
define('REPEAT_EVERY_OTHER', 2);
define('REPEAT_EVERY_THIRD', 3);
define('REPEAT_EVERY_FOURTH', 4);
// $event_repeat_freq_type
if (!defined('REPEAT_EVERY_DAY')) {
    define('REPEAT_EVERY_DAY', 0);
}
if (!defined('REPEAT_EVERY_WEEK')) {
    define('REPEAT_EVERY_WEEK', 1);
}
if (!defined('REPEAT_EVERY_MONTH')) {
    define('REPEAT_EVERY_MONTH', 2);
}
if (!defined('REPEAT_EVERY_YEAR')) {
    define('REPEAT_EVERY_YEAR', 3);
}
if (!defined('REPEAT_EVERY_WORK_DAY')) {
    define('REPEAT_EVERY_WORK_DAY', 4);
}
// $event_repeat_on_num
define('REPEAT_ON_1ST', 1);
define('REPEAT_ON_2ND', 2);
define('REPEAT_ON_3RD', 3);
define('REPEAT_ON_4TH', 4);
define('REPEAT_ON_LAST', 5);
// $event_repeat_on_day
define('REPEAT_ON_SUN', 0);
define('REPEAT_ON_MON', 1);
define('REPEAT_ON_TUE', 2);
define('REPEAT_ON_WED', 3);
define('REPEAT_ON_THU', 4);
define('REPEAT_ON_FRI', 5);
define('REPEAT_ON_SAT', 6);
// $event_repeat_on_freq
define('REPEAT_ON_MONTH', 1);
define('REPEAT_ON_2MONTH', 2);
define('REPEAT_ON_3MONTH', 3);
define('REPEAT_ON_4MONTH', 4);
define('REPEAT_ON_6MONTH', 6);
define('REPEAT_ON_YEAR', 12);
// event sharing values
define('SHARING_PRIVATE', 0);
define('SHARING_PUBLIC', 1);
define('SHARING_BUSY', 2);
define('SHARING_GLOBAL', 3);
// $cat_type
define('TYPE_ON_PATIENT', 0);
define('TYPE_ON_PROVIDER', 1);
define('TYPE_ON_CLINIC', 2);
define('TYPE_ON_THERAPY_GROUP', 3);
//=================================================================
//  Get the global PostCalendar config settings
//    This will save us a lot of time and DB queries later
//=================================================================
define('_SETTING_FIRST_DAY_WEEK', pnModGetVar(__POSTCALENDAR__, 'pcFirstDayOfWeek'));
define('_SETTING_DISPLAY_TOPICS', pnModGetVar(__POSTCALENDAR__, 'pcDisplayTopics'));
define('_SETTING_TEMPLATE', pnModGetVar(__POSTCALENDAR__, 'pcTemplate'));
define('_SETTING_DEFAULT_VIEW', pnModGetVar(__POSTCALENDAR__, 'pcDefaultView'));
//=========================================================================
//  Require and Setup utility classes and functions
//=========================================================================
$pcDir = pnVarPrepForOS(pnModGetInfo(pnModGetIDFromName(__POSTCALENDAR__))['directory']);
require_once("modules/$pcDir/pnincludes/Date/Calc.php");
//=========================================================================
//  grab the global language file
//=========================================================================
require_once("modules/$pcDir/pnlang/eng/global.php");

// (legacy `require_once("modules/$pcDir/pcSmarty.class.php")` removed —
//  the Twig conversion deleted pcSmarty along with library/smarty_legacy/.)
//=========================================================================
//  utility functions for postcalendar
//=========================================================================
function &pcVarPrepForDisplay($s)
{
    $s = nl2br(pnVarPrepForDisplay(postcalendar_removeScriptTags($s)));
    $s = preg_replace('/&amp;(#)?([0-9a-z]+);/i', '&\\1\\2;', $s);
    return $s;
}
function &pcVarPrepHTMLDisplay($s)
{
    $postcalendarRemoveScriptTags = pnVarPrepHTMLDisplay(postcalendar_removeScriptTags($s));
    return $postcalendarRemoveScriptTags;
}
function pcGetTopicName($topicid): string
{
    // not using topics in OpenEMR, so just return nothing
    return '';
}
function &postcalendar_makeValidURL($s)
{
    if (empty($s)) {
        $s = '';
        return $s;
    }

    if (!preg_match('|^http[s]?:\/\/|i', (string) $s)) {
        $s = 'http://' . $s;
    }

    return $s;
}
function postcalendar_removeScriptTags($in)
{
    return preg_replace("/<script.*?>(.*?)<\/script>/", "", ($in ?? ''));
}

function postcalendar_getDate($format = 'Ymd'): string
{
    [$Date, $jumpday, $jumpmonth, $jumpyear, $jumpdate] =
        pnVarCleanFromInput('Date', 'jumpday', 'jumpmonth', 'jumpyear', 'jumpdate');
    if (!isset($Date)) {
        // if we still don't have a date then calculate it
        // check the jump menu, might be a 'jumpdate' input field or m/d/y select lists
        if ($jumpdate) {
            $jumpyear  = substr((string) $jumpdate, 0, 4);
            $jumpmonth = substr((string) $jumpdate, 5, 2);
            $jumpday   = substr((string) $jumpdate, 8, 2);
        } else {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            $lastcaldate = $session->get('lastcaldate');
            $time = !empty($lastcaldate) ? strtotime((string) $lastcaldate) : time();

            $jumpday ??= date('d', $time);

            $jumpmonth ??= date('m', $time);

            $jumpyear ??= date('Y', $time);
        }

        // create the correct date string
        $Date = (int) "$jumpyear$jumpmonth$jumpday";
    }

    $y = substr((string) $Date, 0, 4);
    $m = substr((string) $Date, 4, 2);
    $d = substr((string) $Date, 6, 2);
    OpenEMR\Common\Session\SessionUtil::setSession('lastcaldate', "$y-$m-$d"); // remember the last chosen date
    return date($format, mktime(0, 0, 0, $m, $d, $y));
}

function &postcalendar_today($format = 'Ymd'): string
{
    $time = time();
    $date = date($format, $time);

    return $date;
}

/**
 * Returns the month name translated for the user's current language
 *
 * @param array $args['Date'] date to return month name of
 * @return string month name in user's language
 */
function postcalendar_userapi_getmonthname($args)
{
    extract($args);
    unset($args);
    if (!isset($Date)) {
        return false;
    }

    $month_name = ['01' => _CALJAN, '02' => _CALFEB, '03' => _CALMAR,
                        '04' => _CALAPR, '05' => _CALMAY, '06' => _CALJUN,
                        '07' => _CALJUL, '08' => _CALAUG, '09' => _CALSEP,
                        '10' => _CALOCT, '11' => _CALNOV, '12' => _CALDEC];
    return $month_name[date('m', $Date)];
}

function &postcalendar_userapi_getCategories(): array
{
    $conn = pnDBGetConn();
    $pntable = pnDBGetTables();
    $cat_table = $pntable['postcalendar_categories'];
    $sql = "SELECT pc_catid,pc_catname,pc_constant_id,pc_catcolor,pc_catdesc,
            pc_recurrtype,pc_recurrspec,pc_recurrfreq,pc_duration,
            pc_dailylimit,pc_end_date_flag,pc_end_date_type,pc_end_date_freq,
            pc_end_all_day,pc_cattype,pc_active,pc_seq,aco_spec FROM $cat_table
            ORDER BY pc_catname";
    try {
        $result = $conn->executeQuery($sql);
    } catch (Doctrine\DBAL\Exception) {
        $categories = [];
        return $categories;
    }

    $categories = [];
    $i = 0;
    foreach ($result->iterateNumeric() as $row) {
        [$catid, $catname, $constantid, $catcolor, $catdesc, $rtype, $rspec, $rfreq, $duration, $limit, $end_date_flag, $end_date_type, $end_date_freq, $end_all_day, $cattype, $active, $seq, $aco] = $row;

        $categories[$i]['id']     = $catid;
        $categories[$i]['name']   = $catname;
        $categories[$i]['constantid']   = $constantid;
        $categories[$i]['color']  = $catcolor;
        $categories[$i]['desc'] = $catdesc;
        $categories[$i]['value_cat_type'] = $cattype;
        $categories[$i]['active']   = $active;
        $categories[$i]['sequence']   = $seq;
        $categories[$i]['event_repeat'] = $rtype;
        $rspecs = unserialize($rspec ?? '', ['allowed_classes' => false]);
        $categories[$i]['event_repeat_freq'] = $rspecs['event_repeat_freq'] ?? null;
        $categories[$i]['event_repeat_freq_type'] = $rspecs['event_repeat_freq_type'] ?? null;
        $categories[$i]['event_repeat_on_num'] = $rspecs['event_repeat_on_num'] ?? null;
        $categories[$i]['event_repeat_on_day'] = $rspecs['event_repeat_on_day'] ?? null;
        $categories[$i]['event_repeat_on_freq'] = $rspecs['event_repeat_on_freq'] ?? null;
        $categories[$i]['event_recurrspec'] = $rspecs;
        $categories[$i]['event_duration'] = $duration;
        $categories[$i]['event_durationh'] = (int)($duration / (60 * 60));    //seconds divided by 60 seconds * 60 minutes;
        $categories[$i]['event_durationm'] = ($duration % (60 * 60)) / 60;
        $categories[$i]['end_date_flag'] = $end_date_flag;
        $categories[$i]['end_date_type'] = $end_date_type;
        $categories[$i]['end_date_freq'] = $end_date_freq;
        $categories[$i]['end_all_day'] = $end_all_day;
        $categories[$i]['aco'] = $aco;
        $categories[$i++]['dailylimit'] = $limit;
    }

    return $categories;
}

function &postcalendar_userapi_getTopics()
{
    $conn = pnDBGetConn();
    $pntable = pnDBGetTables();
    $topics_table = $pntable['topics'];
    $topics_column = &$pntable['topics_column'];
    $sql = "SELECT $topics_column[topicid], $topics_column[topictext], $topics_column[topicname]
            FROM $topics_table
            ORDER BY $topics_column[topictext]";
    try {
        $result = $conn->executeQuery($sql);
    } catch (Doctrine\DBAL\Exception) {
        $data = false;
        return $data;
    }

    $data = [];
    $i = 0;
    foreach ($result->iterateNumeric() as $row) {
        [$data[$i]['id'], $data[$i]['text'], $data[$i++]['name']] = $row;
    }

    return $data;
}

function postcalendar_footer(): string
{
    // lets get the module's information
    $modinfo = pnModGetInfo(pnModGetIDFromName(__POSTCALENDAR__));
    //$footer = "<p align=\"right\"><a href=\"http://www.postcalendar.tv\">PostCalendar v$modinfo[version]</a></p>";
    $footer = "";
    return $footer;
}
