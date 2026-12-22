<?php

/**
 * API for the calendar
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2002 The PostCalendar Team
 * @copyright Copyright (c) 2021 Brady Miller <brady.g.miller@gmail.com>
 * @author    The PostCalendar Team
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
*/

use OpenEMR\Appointment\Schedule\TotalScheduleLink;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Calendar\Month;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Controllers\Interface\Calendar\DailyScheduleController;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Appointments\CalendarFilterEvent;
use OpenEMR\Events\Appointments\CalendarUserGetEventsFilter;
use OpenEMR\Events\Core\ScriptFilterEvent;
use OpenEMR\Events\Core\StyleFilterEvent;
use OpenEMR\PostCalendar\CalendarRenderer;
use OpenEMR\PostCalendar\LegacyInputNarrowing;
use OpenEMR\PostCalendar\ViewModel\CalendarHoverDetails;
use OpenEMR\PostCalendar\ViewModel\CalendarRenderDataBuilder;
use OpenEMR\PostCalendar\ViewModel\CalendarViewModel;
use OpenEMR\PostCalendar\ViewModel\ViewType;
use OpenEMR\PostCalendar\ViewModel\VisitListLoader;
use OpenEMR\Services\PatientService;
use OpenEMR\Services\UserService;

if (!defined('__POSTCALENDAR__')) {
    @define('__POSTCALENDAR__', 'PostCalendar');
}

/**
 *  $Id$
 *
 *  PostCalendar::PostNuke Events Calendar Module
 *  Copyright (C) 2002  The PostCalendar Team
 *  http://postcalendar.tv
 *
 *  This program is free software; you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation; either version 2 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  You should have received a copy of the GNU General Public License
 *  along with this program; if not, write to the Free Software
 *  Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA
 *
 *  To read the license please read the docs/license.txt or visit
 *  http://www.gnu.org/copyleft/gpl.html
 */

//=========================================================================
//  Require utility classes
//=========================================================================

require_once(OEGlobalsBag::getInstance()->getProjectDir() . "/library/group.inc.php");
require_once(OEGlobalsBag::getInstance()->getProjectDir() . "/library/encounter_events.inc.php");
$pcModInfo = pnModGetInfo(pnModGetIDFromName(__POSTCALENDAR__));
$pcDir = pnVarPrepForOS($pcModInfo['directory']);
require_once("modules/$pcDir/common.api.php");
unset($pcModInfo, $pcDir);

/**
 *  Builds the calendar display
 *  @param string $Date mm/dd/yyyy format (we should use timestamps)
 *  @return string generated html output
 *  @access public
 */
function postcalendar_userapi_buildView($args): string
{
    $print = pnVarCleanFromInput('print');
    $show_days = pnVarCleanFromInput('show_days');
    extract($args);
    unset($args);
    $cacheid ??= null;
    $starting_date ??= '';
    $ending_date ??= '';
    $viewtype ??= '';
    $schedule_start = OEGlobalsBag::getInstance()->getInt('schedule_start');
    $schedule_end = OEGlobalsBag::getInstance()->getInt('schedule_end');

    // $times is an array of associative arrays, where each sub-array
    // has keys 'hour', 'minute' and 'mer'.
    //
    $times = [];

    // For each hour in the schedule...
    //
    for ($blocknum = $schedule_start; $blocknum <= $schedule_end; $blocknum++) {
        $mer = ($blocknum >= 12) ? 'pm' : 'am';

        // $minute is an array of time slot strings within this hour.
        $minute = ['00'];

        for ($minutes = OEGlobalsBag::getInstance()->get('calendar_interval'); $minutes <= 60; $minutes += OEGlobalsBag::getInstance()->get('calendar_interval')) {
            if ($minutes <= '9') {
                $under_ten = "0" . $minutes;
                $minute[] = "$under_ten";
            } elseif ($minutes >= '60') {
                break;
            } else {
                $minute[] = "$minutes";
            }
        }

        foreach ($minute as $m) {
            $times[] = ["hour" => $blocknum, "minute" => $m, "mer" => $mer];
        }
    }

    //=================================================================
    //  get the module's information
    //=================================================================
    $modinfo = pnModGetInfo(pnModGetIDFromName(__POSTCALENDAR__));
    $pcDir = $modinfo['directory'];
    unset($modinfo);

    //=================================================================
    //  grab the for post variable
    //=================================================================
    // $pc_username = pnVarCleanFromInput('pc_username');
    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    $pc_username = $session->get('pc_username') ?? ''; // from Michael Brinson 2006-09-19
    $category = pnVarCleanFromInput('pc_category');
    $topic    = pnVarCleanFromInput('pc_topic');

    //=================================================================
    //  set the correct date
    //=================================================================
    $Date = postcalendar_getDate();

    $viewtype ??= 'month';

    //=================================================================
    //  Find out what Template we're using
    //=================================================================
    $template_name = _SETTING_TEMPLATE;
    $template_name ??= 'default';

    //=================================================================
    //  Grab the current theme information
    //=================================================================
    global $bgcolor1, $bgcolor2, $bgcolor3, $bgcolor4, $bgcolor5, $bgcolor6, $textcolor1, $textcolor2;

    //=================================================================
    //  Insert necessary JavaScript into the page
    //=================================================================
    $pageSetupResult = pnModAPIFunc(__POSTCALENDAR__, 'user', 'pageSetup');
    // pnModAPIFunc returns mixed; the @return string on this function
    // means we have to narrow it before concatenating + returning.
    $output = is_string($pageSetupResult) ? $pageSetupResult : '';

    if (true) {
        //=================================================================
        //  Let's just finish setting things up
        //=================================================================
        $the_year   = substr($Date, 0, 4);
        $the_month  = substr($Date, 4, 2);
        $the_day    = substr($Date, 6, 2);
        $last_day = Date_Calc::daysInMonth($the_month, $the_year);

        //=================================================================
        //  populate the template object with information for
        //  Month Names, Long Day Names and Short Day Names
        //  as translated in the language files
        //  (may be adding more here soon - based on need)
        //=================================================================
        $pc_month_names = [_CALJAN,_CALFEB,_CALMAR,_CALAPR,_CALMAY,_CALJUN,
            _CALJUL,_CALAUG,_CALSEP,_CALOCT,_CALNOV,_CALDEC];

        $pc_short_day_names = [_CALSUNDAYSHORT, _CALMONDAYSHORT,
            _CALTUESDAYSHORT, _CALWEDNESDAYSHORT,
            _CALTHURSDAYSHORT, _CALFRIDAYSHORT,
            _CALSATURDAYSHORT];

        $pc_long_day_names = [_CALSUNDAY, _CALMONDAY,
            _CALTUESDAY, _CALWEDNESDAY,
            _CALTHURSDAY, _CALFRIDAY,
            _CALSATURDAY];
        //=================================================================
        //  here we need to set up some information for later
        //  variable creation.  This helps us establish the correct
        //  date ranges for each view.  There may be a better way
        //  to handle all this, but my brain hurts, so your comments
        //  are very appreciated and welcomed.
        //=================================================================
        switch (_SETTING_FIRST_DAY_WEEK) {
            case _IS_MONDAY:
                $pc_array_pos = 1;
                $first_day  = date('w', mktime(0, 0, 0, $the_month, 0, $the_year));
                $week_day   = date('w', mktime(0, 0, 0, $the_month, $the_day - 1, $the_year));
                $end_dow    = date('w', mktime(0, 0, 0, $the_month, $last_day, $the_year));
                $the_last_day = $end_dow != 0 ? $last_day + (7 - $end_dow) : $last_day;
                break;
            case _IS_SATURDAY:
                $pc_array_pos = 6;
                $first_day  = date('w', mktime(0, 0, 0, $the_month, 2, $the_year));
                $week_day   = date('w', mktime(0, 0, 0, $the_month, $the_day + 1, $the_year));
                $end_dow    = date('w', mktime(0, 0, 0, $the_month, $last_day, $the_year));
                if ($end_dow == 6) {
                    $the_last_day = $last_day + 6;
                } elseif ($end_dow != 5) {
                    $the_last_day = $last_day + (5 - $end_dow);
                } else {
                    $the_last_day = $last_day;
                }
                break;
            case _IS_SUNDAY:
            default:
                $pc_array_pos = 0;
                $first_day  = date('w', mktime(0, 0, 0, $the_month, 1, $the_year));
                $week_day   = date('w', mktime(0, 0, 0, $the_month, $the_day, $the_year));
                $end_dow    = date('w', mktime(0, 0, 0, $the_month, $last_day, $the_year));
                $the_last_day = $end_dow != 6 ? $last_day + (6 - $end_dow) : $last_day;
                break;
        }

        // passing the times array to the tpl the times array is for the days schedule
        // load the table width to the template

        //=================================================================
        //  Week View is a bit of a pain in the ass, so we need to
        //  do some extra setup for that view.  This section will
        //  find the correct starting and ending dates for a given
        //  seven day period, based on the day of the week the
        //  calendar is setup to run under (Sunday, Saturday, Monday)
        //=================================================================
        $first_day_of_week = sprintf('%02d', $the_day - $week_day);
        $week_first_day = date('m/d/Y', mktime(0, 0, 0, $the_month, $first_day_of_week, $the_year));
        [$week_first_day_month, $week_first_day_date, $week_first_day_year] = explode('/', $week_first_day);
        $week_first_day_month_name = pnModAPIFunc(
            __POSTCALENDAR__,
            'user',
            'getmonthname',
            ['Date' => mktime(0, 0, 0, $week_first_day_month, $week_first_day_date, $week_first_day_year)]
        );
        $week_last_day = date('m/d/Y', mktime(0, 0, 0, $the_month, $first_day_of_week + 6, $the_year));
        [$week_last_day_month, $week_last_day_date, $week_last_day_year] = explode('/', $week_last_day);
        $week_last_day_month_name = pnModAPIFunc(
            __POSTCALENDAR__,
            'user',
            'getmonthname',
            ['Date' => mktime(0, 0, 0, $week_last_day_month, $week_last_day_date, $week_last_day_year)]
        );

        $week_view_start = date('Y-m-d', mktime(0, 0, 0, $the_month, $first_day_of_week, $the_year));
        $week_view_end = date('Y-m-d', mktime(0, 0, 0, $the_month, $first_day_of_week + 6, $the_year));

        //=================================================================
        //  Setup some information so we know the actual month's dates
        //  also get today's date for later use and highlighting
        //=================================================================
        $month_view_start = date('Y-m-d', mktime(0, 0, 0, $the_month, 1, $the_year));
        $month_view_end   = date('Y-m-t', mktime(0, 0, 0, $the_month, 1, $the_year));
        $today_date = postcalendar_today('%Y-%m-%d');

        //=================================================================
        //  Setup the starting and ending date ranges for pcGetEvents()
        //=================================================================
        switch ($viewtype) {
            case 'day':
                $starting_date = date('m/d/Y', mktime(0, 0, 0, $the_month, $the_day, $the_year));
                $ending_date   = date('m/d/Y', mktime(0, 0, 0, $the_month, $the_day, $the_year));
                break;
            case 'week':
                $starting_date = "$week_first_day_month/$week_first_day_date/$week_first_day_year";
                $ending_date   = "$week_last_day_month/$week_last_day_date/$week_last_day_year";
                $calendarView  = Date_Calc::getCalendarWeek(
                    $week_first_day_date,
                    $week_first_day_month,
                    $week_first_day_year,
                    '%Y-%m-%d'
                );
                break;
            case 'month':
                $starting_date = date('m/d/Y', mktime(0, 0, 0, $the_month, 1 - $first_day, $the_year));
                $ending_date   = date('m/d/Y', mktime(0, 0, 0, $the_month, $the_last_day, $the_year));
                $calendarView  = Date_Calc::getCalendarMonth($the_month, $the_year, '%Y-%m-%d');
                break;
            case 'year':
                $starting_date = date('m/d/Y', mktime(0, 0, 0, 1, 1, $the_year));
                $ending_date   = date('m/d/Y', mktime(0, 0, 0, 1, 1, $the_year + 1));
                $calendarView  = Date_Calc::getCalendarYear($the_year, '%Y-%m-%d');
                break;
        }


        //=================================================================
        //  Identify the Providers whose schedules we should load
        //=================================================================

                //==================================
                // FACILITY FILTERING (CHEMED)
        $userService = new UserService();
        $pc_facility = $session->get('pc_facility');
        if ($pc_facility) {
            $provinfo = $userService->getUsersForCalendar($pc_facility);
            if (!$provinfo) {
                $provinfo = $userService->getUserForCalendar($session->get('authUserID'));
            }
        } else {
            $provinfo = $userService->getUsersForCalendar();
        }

                // EOS FACILITY FILTERING (CHEMED)
                //==================================

        $single = [];
                $provIDs = [];  // array of numeric provider IDs

        // filter the display on the requested username, the provinfo array is
        // used to build columns in the week view.

        foreach ($provinfo as $provider) {
            if (is_array($pc_username)) {
                foreach ($pc_username as $uname) {
                    if (!empty($pc_username) && $provider['username'] == $uname) {
                        $single[] = $provider;
                        $provIDs[] = $provider['id'];
                    }
                }
            } else {
                if (!empty($pc_username) && $provider['username'] == $pc_username) {
                    $single[] = $provider;
                    $provIDs[] = $provider['id'];
                }
            }
        }

        if ($single != null) {
            $provinfo = $single;
        }

        //=================================================================
        //  Load the events
        //=================================================================
        if ($viewtype != 'year') {
            $eventsByDate =& postcalendar_userapi_pcGetEvents(['start' => $starting_date,'end' => $ending_date, 'viewtype' => $viewtype, 'provider_id' => $provIDs]);
        } else {
            $eventsByDate = [];
        }


        //=================================================================
        //  Create an array with the day names in the correct order
        //=================================================================
        $daynames = [];
        $numDays = count($pc_long_day_names);
        for ($i = 0; $i < $numDays; $i++) {
            if ($pc_array_pos >= $numDays) {
                $pc_array_pos = 0;
            }

            $daynames[] = $pc_long_day_names[$pc_array_pos];
            $pc_array_pos++;
        }

        unset($numDays);
        $sdaynames = [];
        $numDays = count($pc_short_day_names);
        for ($i = 0; $i < $numDays; $i++) {
            if ($pc_array_pos >= $numDays) {
                $pc_array_pos = 0;
            }

            $sdaynames[] = $pc_short_day_names[$pc_array_pos];
            $pc_array_pos++;
        }

        unset($numDays);

        //=================================================================
        //  Prepare some values for the template
        //=================================================================
        $prev_month = Date_Calc::beginOfPrevMonth(1, $the_month, $the_year, '%Y%m%d');
        $next_month = Date_Calc::beginOfNextMonth(1, $the_month, $the_year, '%Y%m%d');

        $pc_prev = pnModURL(
            __POSTCALENDAR__,
            'user',
            'view',
            ['viewtype' => 'month',
            'Date' => $prev_month,
            'pc_username' => $pc_username,
            'pc_category' => $category,
            'pc_topic' => $topic]
        );

        $pc_next = pnModURL(
            __POSTCALENDAR__,
            'user',
            'view',
            ['viewtype' => 'month',
            'Date' => $next_month,
            'pc_username' => $pc_username,
            'pc_category' => $category,
            'pc_topic' => $topic]
        );

        $prev_day = Date_Calc::prevDay($the_day, $the_month, $the_year, '%Y%m%d');
        $next_day = Date_Calc::nextDay($the_day, $the_month, $the_year, '%Y%m%d');
        $pc_prev_day = pnModURL(
            __POSTCALENDAR__,
            'user',
            'view',
            ['viewtype' => 'day',
            'Date' => $prev_day,
            'pc_username' => $pc_username,
            'pc_category' => $category,
            'pc_topic' => $topic]
        );

        $pc_next_day = pnModURL(
            __POSTCALENDAR__,
            'user',
            'view',
            ['viewtype' => 'day',
            'Date' => $next_day,
            'pc_username' => $pc_username,
            'pc_category' => $category,
            'pc_topic' => $topic]
        );

        $prev_week = date('Ymd', mktime(0, 0, 0, $week_first_day_month, $week_first_day_date - 7, $week_first_day_year));
        $next_week = date('Ymd', mktime(0, 0, 0, $week_last_day_month, $week_last_day_date + 1, $week_last_day_year));
        $pc_prev_week = pnModURL(
            __POSTCALENDAR__,
            'user',
            'view',
            ['viewtype' => 'week',
            'Date' => $prev_week,
            'pc_username' => $pc_username,
            'pc_category' => $category,
            'pc_topic' => $topic]
        );
        $pc_next_week = pnModURL(
            __POSTCALENDAR__,
            'user',
            'view',
            ['viewtype' => 'week',
            'Date' => $next_week,
            'pc_username' => $pc_username,
            'pc_category' => $category,
            'pc_topic' => $topic]
        );

        $prev_year = date('Ymd', mktime(0, 0, 0, 1, 1, $the_year - 1));
        $next_year = date('Ymd', mktime(0, 0, 0, 1, 1, $the_year + 1));
        $pc_prev_year = pnModURL(
            __POSTCALENDAR__,
            'user',
            'view',
            ['viewtype' => 'year',
            'Date' => $prev_year,
            'pc_username' => $pc_username,
            'pc_category' => $category,
            'pc_topic' => $topic]
        );
        $pc_next_year = pnModURL(
            __POSTCALENDAR__,
            'user',
            'view',
            ['viewtype' => 'year',
            'Date' => $next_year,
            'pc_username' => $pc_username,
            'pc_category' => $category,
            'pc_topic' => $topic]
        );

        //=================================================================
        //  Populate the template
        //=================================================================
        $all_categories = pnModAPIFunc(__POSTCALENDAR__, 'user', 'getCategories');

        if (isset($calendarView)) {
        }

        if ($viewtype == "week") {
            $last_blocks = [];
            foreach ($eventsByDate as $cdate => $day) {
                if (!empty($day['blocks'])) {
                    $tblock = array_reverse($day['blocks']);
                    $last_blocks[$cdate] = count($tblock) - 1;
                    for ($i = 0; $i < count($tblock); $i++) {
                        if (!empty($tblock[$i])) {
                            $last_blocks[$cdate] = count($tblock) - $i;
                            break;
                        }
                    }
                }
            }

        }


        // $provinfo[count($provinfo) +1] = array("id" => "","lname" => "Other");

        if (pnVarCleanFromInput("show_days") != 1) {
        }

        // we fire off events to grab any additional module scripts or css files that desire to adjust the calendar
        $scriptFilterEvent = new ScriptFilterEvent('pnuserapi.php');
        $scriptFilterEvent->setContextArgument('viewtype', $viewtype);
        $calendarScripts = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch($scriptFilterEvent, ScriptFilterEvent::EVENT_NAME);

        $styleFilterEvent = new StyleFilterEvent('pnuserapi.php');
        $styleFilterEvent->setContextArgument('viewtype', $viewtype);
        $calendarStyles = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch($styleFilterEvent, StyleFilterEvent::EVENT_NAME);

    };

    // Year view has no template — it falls through to the page-setup
    // output without a rendered body, same behavior the legacy "if no
    // viewtype matches" path had. Everything else (month/week/day,
    // each in their screen and print variants) goes through the
    // CalendarRenderer + builder.
    if (in_array($viewtype, ['month', 'week', 'day'], true)) {
        // After the in_array guard, $viewtype is 'month'|'week'|'day'.
        // Array dispatch avoids the cascade-of-tautologies PHPStan
        // flags when sequential match arms (or if/elseif chains)
        // narrow each other (by the third arm, $viewtype would
        // already be the literal value being compared).
        $isPrint = (bool) $print;
        $vmTypeMap = [
            'month' => $isPrint ? ViewType::MonthPrint : ViewType::Month,
            'week'  => $isPrint ? ViewType::WeekPrint  : ViewType::Week,
            'day'   => $isPrint ? ViewType::DayPrint   : ViewType::Day,
        ];
        // Lookup is guaranteed-present because the in_array guard
        // above narrows $viewtype to one of the three map keys.
        $vmType = $vmTypeMap[$viewtype];
        $vm = new CalendarViewModel(
            viewType: $vmType,
            firstDayOfWeek: (int) pnModGetVar(__POSTCALENDAR__, 'pcFirstDayOfWeek')
        );
        $builder = new CalendarRenderDataBuilder($vm);
        $apptStyle = OEGlobalsBag::getInstance()->getInt('calendar_appt_style');
        // The legacy entry-point variables — $eventsByDate, $provinfo,
        // $times, $Date, $pc_prev*, etc. — all come from extract()'d
        // $args and pnVarCleanFromInput() and are mixed-typed at the
        // PHPStan level. Narrow each into the typed shape the builder
        // methods expect via LegacyInputNarrowing.
        $aEvents = LegacyInputNarrowing::dateEvents($eventsByDate ?? null);
        $aEvents = (new CalendarHoverDetails(withPatientDetails: AclMain::aclCheckCore('patients', 'demo')))->attach($aEvents);
        $providersList = LegacyInputNarrowing::rowList($provinfo ?? null);
        $shortDayNames = LegacyInputNarrowing::stringList($pc_short_day_names);
        $dateStr = LegacyInputNarrowing::stringValue($Date);
        $isTwelveHourFormat = OEGlobalsBag::getInstance()->getInt('time_display_format') === 1;
        $visitListLoader = new VisitListLoader();
        $visitLists = $visitListLoader->schedule(array_keys($aEvents), $providersList);
        // TPL_IMAGE_PATH is what pcSmarty's constructor builds at
        // pcSmarty.class.php:120. Re-build it here from the same inputs
        // so the new path doesn't depend on the legacy class.
        $pcDirStr = LegacyInputNarrowing::stringValue($pcDir);
        $tplNameStr = LegacyInputNarrowing::stringValue($template_name, 'default');
        $tplImagePath = OEGlobalsBag::getInstance()->getKernel()->getRootDir()
            . '/main/calendar/modules/' . $pcDirStr . '/pntemplates/' . $tplNameStr . '/images';

        if ($vmType === ViewType::WeekPrint) {
            $renderData = $builder->buildWeekPrintRenderData(
                $aEvents,
                $providersList,
                $dateStr,
                $shortDayNames,
                $apptStyle,
                $tplImagePath,
                $visitLists,
                $isTwelveHourFormat
            );
        } elseif ($vmType === ViewType::DayPrint) {
            $intervalInt = LegacyInputNarrowing::intValue(
                OEGlobalsBag::getInstance()->get('calendar_interval'),
                30
            );
            $renderData = $builder->buildDayPrintRenderData(
                $aEvents,
                $providersList,
                LegacyInputNarrowing::timeRows($times),
                $intervalInt,
                $dateStr,
                $shortDayNames,
                $apptStyle,
                $tplImagePath,
                $isTwelveHourFormat,
                $visitLists
            );
        } elseif ($vmType === ViewType::Month) {
            // Screen view — needs the picker + nav scaffolding.
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            $languageDirection = $session->get('language_direction');
            $chevLeft = $languageDirection === 'ltr' ? 'fa-chevron-circle-left' : 'fa-chevron-circle-right';
            $chevRight = $languageDirection === 'ltr' ? 'fa-chevron-circle-right' : 'fa-chevron-circle-left';

            // monthSelector.php is the legacy jump-to-month dropdown.
            // The Twig template renders it via {{ monthSelectorHtml|raw }}.
            $caldate = strtotime($Date);
            $cMonth = $caldate !== false ? date('m', $caldate) : '';
            $cYear = $caldate !== false ? date('Y', $caldate) : '';
            $cDay = $caldate !== false ? date('d', $caldate) : '';
            ob_start();
            include OEGlobalsBag::getInstance()->getProjectDir() . '/interface'
                . '/main/calendar/modules/PostCalendar/pntemplates/default/views/monthSelector.php';
            $monthSelectorHtml = ob_get_clean();

            $facilitiesList = [];
            $sessionAuthUserID = $session->get('authUserID');
            $sessionAuthorizedUser = $session->get('authorizeduser');
            $facilitiesList = $sessionAuthorizedUser == 1 ? getFacilities() : getUserFacilities($sessionAuthUserID);

            // Month-screen page header — month name via Month::label() (translated +
            // statically-extractable), year via text(date('Y')).
            $currentMonthLabelTs = strtotime($Date);
            $currentMonthLabel = $currentMonthLabelTs !== false
                ? text(Month::from((int) date('n', $currentMonthLabelTs))->label())
                    . ' ' . text(date('Y', $currentMonthLabelTs))
                : '';

            $renderData = $builder->buildMonthScreenRenderData(
                $aEvents,
                $providersList,
                LegacyInputNarrowing::rowList($provinfo ?? null),
                LegacyInputNarrowing::rowList($facilitiesList),
                $dateStr,
                $shortDayNames,
                LegacyInputNarrowing::intValue($pc_facility),
                $apptStyle,
                $tplImagePath,
                OEGlobalsBag::getInstance()->getString('webroot'),
                LegacyInputNarrowing::stringValue($pc_prev),
                LegacyInputNarrowing::stringValue($pc_next),
                $chevLeft,
                $chevRight,
                LegacyInputNarrowing::stringValue($monthSelectorHtml),
                !OEGlobalsBag::getInstance()->getBoolean('restrict_user_facility'),
                $currentMonthLabel,
                $visitLists,
                $visitListLoader->statuses(),
                $isTwelveHourFormat
            );
        } elseif ($vmType === ViewType::Day) {
            // Day-screen: same scaffolding as month-screen plus timed-view
            // geometry inputs.
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            $languageDirection = $session->get('language_direction');
            $chevLeft = $languageDirection === 'ltr' ? 'fa-chevron-circle-left' : 'fa-chevron-circle-right';
            $chevRight = $languageDirection === 'ltr' ? 'fa-chevron-circle-right' : 'fa-chevron-circle-left';

            $caldate = strtotime($Date);
            $cMonth = $caldate !== false ? date('m', $caldate) : '';
            $cYear = $caldate !== false ? date('Y', $caldate) : '';
            $cDay = $caldate !== false ? date('d', $caldate) : '';
            ob_start();
            include OEGlobalsBag::getInstance()->getProjectDir()
                . '/interface/main/calendar/modules/PostCalendar/pntemplates/default/views/monthSelector.php';
            $monthSelectorHtml = ob_get_clean();

            $facilitiesList = [];
            $sessionAuthUserID = $session->get('authUserID');
            $sessionAuthorizedUser = $session->get('authorizeduser');
            $facilitiesList = $sessionAuthorizedUser == 1 ? getFacilities() : getUserFacilities($sessionAuthUserID);

            // Day-screen page header — legacy used dateformat(strtotime($atmp[0]), true)
            // which respects user language for day/month names and date ordering.
            $dayHeaderTs = strtotime($Date);
            $dayHeaderLabel = $dayHeaderTs !== false ? dateformat($dayHeaderTs, true) : '';

            $intervalInt = LegacyInputNarrowing::intValue(
                OEGlobalsBag::getInstance()->get('calendar_interval'),
                30
            );

            $renderData = $builder->buildDayScreenRenderData(
                $aEvents,
                $providersList,
                LegacyInputNarrowing::rowList($provinfo ?? null),
                LegacyInputNarrowing::rowList($facilitiesList),
                LegacyInputNarrowing::timeRows($times),
                $intervalInt,
                $dateStr,
                $shortDayNames,
                LegacyInputNarrowing::intValue($pc_facility),
                $apptStyle,
                $tplImagePath,
                OEGlobalsBag::getInstance()->getString('webroot'),
                LegacyInputNarrowing::stringValue($pc_prev_day),
                LegacyInputNarrowing::stringValue($pc_next_day),
                $chevLeft,
                $chevRight,
                LegacyInputNarrowing::stringValue($monthSelectorHtml),
                !OEGlobalsBag::getInstance()->getBoolean('restrict_user_facility'),
                $dayHeaderLabel,
                $isTwelveHourFormat,
                $visitLists,
                $visitListLoader->statuses()
            );
        } elseif ($vmType === ViewType::Week) {
            // Week-screen: like day-screen but 7 day-columns per provider.
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            $languageDirection = $session->get('language_direction');
            $chevLeft = $languageDirection === 'ltr' ? 'fa-chevron-circle-left' : 'fa-chevron-circle-right';
            $chevRight = $languageDirection === 'ltr' ? 'fa-chevron-circle-right' : 'fa-chevron-circle-left';

            $caldate = strtotime($Date);
            $cMonth = $caldate !== false ? date('m', $caldate) : '';
            $cYear = $caldate !== false ? date('Y', $caldate) : '';
            $cDay = $caldate !== false ? date('d', $caldate) : '';
            ob_start();
            include OEGlobalsBag::getInstance()->getProjectDir() . '/interface'
                . '/main/calendar/modules/PostCalendar/pntemplates/default/views/monthSelector.php';
            $monthSelectorHtml = ob_get_clean();

            $sessionAuthUserID = $session->get('authUserID');
            $sessionAuthorizedUser = $session->get('authorizeduser');
            $facilitiesList = $sessionAuthorizedUser == 1 ? getFacilities() : getUserFacilities($sessionAuthUserID);

            // Week-screen page header — legacy emitted "$first_month_name $first_day - $last_month_name $last_day"
            // where the month-names came from the localized pnModAPIFunc('getmonthname')
            // helper. Month::label() now provides the same translated month name.
            $eventDates = array_keys($aEvents);
            $firstDateTs = !empty($eventDates) ? strtotime($eventDates[0]) : false;
            $lastDateTs = !empty($eventDates) ? strtotime($eventDates[count($eventDates) - 1]) : false;
            $weekHeaderLabel = ($firstDateTs !== false && $lastDateTs !== false)
                ? text(Month::from((int) date('n', $firstDateTs))->label())
                    . ' ' . text(date('d', $firstDateTs))
                    . ' - '
                    . text(Month::from((int) date('n', $lastDateTs))->label())
                    . ' ' . text(date('d', $lastDateTs))
                : '';

            $intervalInt = LegacyInputNarrowing::intValue(
                OEGlobalsBag::getInstance()->get('calendar_interval'),
                30
            );

            $renderData = $builder->buildWeekScreenRenderData(
                $aEvents,
                $providersList,
                LegacyInputNarrowing::rowList($provinfo ?? null),
                LegacyInputNarrowing::rowList($facilitiesList),
                LegacyInputNarrowing::timeRows($times),
                $intervalInt,
                $dateStr,
                $shortDayNames,
                LegacyInputNarrowing::intValue($pc_facility),
                $apptStyle,
                $tplImagePath,
                OEGlobalsBag::getInstance()->getString('webroot'),
                LegacyInputNarrowing::stringValue($pc_prev_week),
                LegacyInputNarrowing::stringValue($pc_next_week),
                $chevLeft,
                $chevRight,
                LegacyInputNarrowing::stringValue($monthSelectorHtml),
                !OEGlobalsBag::getInstance()->getBoolean('restrict_user_facility'),
                $weekHeaderLabel,
                $isTwelveHourFormat,
                visitLists: $visitLists,
                appointmentStatuses: $visitListLoader->statuses()
            );
        } else {
            $renderData = $builder->buildMonthPrintRenderData(
                $aEvents,
                $providersList,
                $dateStr,
                $shortDayNames,
                $apptStyle,
                $visitLists,
                $isTwelveHourFormat
            );
        }
        $renderData['PRINT_VIEW'] = $print ? 1 : 0;
        $renderData['viewtype'] = $viewtype;
        // Whether a drag asks before it saves, and whether its times are 9:15am or 09:15
        // (library/js/calendarDragDrop.js).
        $renderData['dragConfirm'] = OEGlobalsBag::getInstance()->getString('calendar_drag_confirm', 'date_or_provider');
        $renderData['twelveHourTimes'] = $isTwelveHourFormat;
        // The day view's Daily Schedule buttons (UI/UX Enhancements > Schedule Windows).
        $renderData['scheduleWindows'] = OEGlobalsBag::getInstance()->getBoolean(DailyScheduleController::SWITCH_GLOBAL);
        // The header's Total Schedule button: the dates and providers in view.
        $renderData['totalSchedule'] = $renderData['scheduleWindows']
            ? TotalScheduleLink::forCalendarView($viewtype, $starting_date, $ending_date, $providersList) : null;
        // body_class for header.html.twig <body> tag — legacy template
        // read this from session.language_direction inside a [-php-]
        // block. Pass it explicitly here so the screen views show the
        // right LTR/RTL class on body.
        $bodyClassSession = SessionWrapperFactory::getInstance()->getActiveSession()->get('language_direction');
        $renderData['body_class'] = is_string($bodyClassSession) ? $bodyClassSession : '';

        $renderData['HEADER_SCRIPTS'] = $calendarScripts->getScripts();
        $renderData['HEADER_STYLES'] = $calendarStyles->getStyles();

        $newTpl = CalendarRenderer::create();
        foreach ($renderData as $k => $v) {
            $newTpl->assign($k, $v);
        }
        if ($print) {
            echo "<html><head>";
            echo "</head><body>\n";
            echo $output;
            echo $newTpl->render("calendar/default/views/$viewtype/default.html.twig");
            echo postcalendar_footer();
            echo "\n</body></html>";
            exit;
        }
        $output .= "\n\n<!-- START POSTCALENDAR OUTPUT [-: HTTP://POSTCALENDAR.TV :-] -->\n\n";
        $output .= $newTpl->render("calendar/default/views/$viewtype/default.html.twig");
        $output .= "\n\n<!-- END POSTCALENDAR OUTPUT [-: HTTP://POSTCALENDAR.TV :-] -->\n\n";
        return $output;
    }

    // All renderable viewtypes (day/week/month + their print variants)
    // run through the CalendarRenderer branch above. Year view has no
    // template directory in pntemplates/ so it never reached the legacy
    // fetch/display path either. This unreachable-by-design situation
    // returns the page-setup output without a template body — same
    // behavior the legacy "if no viewtype matches" path would have had.
    return $output;
}

/**
 *  postcalendar_userapi_pcQueryEventsFA
 *  Returns an array containing the event's information for first available queiries
 *  @params array(key=>value)
 *  @params string key eventstatus
 *  @params int value -1 == hidden ; 0 == queued ; 1 == approved
 *  @return array $events[][]
 */
function &postcalendar_userapi_pcQueryEventsFA($args): array
{

    $end = '0000-00-00';
    extract($args);
    $event_status ??= null;
    $provider_id ??= '';
    $userid ??= 0;
    $nuke_users ??= [];
    $eventstatus = 1;
    if (is_numeric($event_status)) {
        $eventstatus = $event_status;
    }

    $start ??= Date_Calc::dateNow('%Y-%m-%d');

    [$sy, $sm, $sd] = explode('-', (string) $start);

    $conn = pnDBGetConn();
    $pntable = pnDBGetTables();
  // link to the events tables
    $table      =  $pntable['postcalendar_events'];
    $cattable   =  $pntable['postcalendar_categories'];
// RM add address
    $sql = "SELECT DISTINCT a.pc_eid,  a.pc_informant, a.pc_catid, a.pc_title, " .
    "a.pc_time, a.pc_hometext, a.pc_eventDate, a.pc_duration, a.pc_endDate, " .
    "a.pc_startTime, a.pc_recurrtype, a.pc_recurrfreq, a.pc_recurrspec, " .
    "a.pc_topic, a.pc_alldayevent, a.pc_location, a.pc_conttel, " .
    "a.pc_contname, a.pc_contemail, a.pc_website, a.pc_fee, a.pc_sharing, " .
    "a.pc_prefcatid, " .
    "b.pc_catcolor, b.pc_catname, b.pc_catdesc, b.pc_cattype, a.pc_pid, a.pc_aid, " .
    "concat(u.fname,' ',u.lname) as provider_name, " .
    "concat(pd.fname,' ',pd.lname) as patient_name, " .
    "concat(u2.fname, ' ', u2.lname) as owner_name,  " .
    "CONCAT_WS(CHAR(10), NULLIF(CONCAT_WS(', ', NULLIF(pd.street, ''), NULLIF(pd.street_line_2, '')), ''), NULLIF(CONCAT_WS(', ', NULLIF(pd.city, ''), NULLIF(CONCAT_WS(' ', NULLIF(pd.state, ''), NULLIF(pd.postal_code, '')), '')), '')) as patient_address,"  . "pd.DOB as patient_dob, " .
    "a.pc_facility" .
    "FROM  $table AS a " .
    "LEFT JOIN $cattable AS b ON b.pc_catid = a.pc_catid " .
    "LEFT JOIN users as u ON a.pc_aid = u.id " .
    "LEFT JOIN users as u2 ON a.pc_aid = u2.id " .
    "LEFT JOIN patient_data as pd ON a.pc_pid=pd.pid " .
    "WHERE a.pc_eventstatus = '" . pnVarPrepForStore($eventstatus) . "' " .
    "AND (a.pc_endDate >= '" . pnVarPrepForStore($start) . "' OR a.pc_endDate IS NULL) " .
    "AND a.pc_eventDate <= '" . pnVarPrepForStore($end) . "' " .
    "AND (a.pc_aid = '" . pnVarPrepForStore($provider_id) . "' OR a.pc_aid = '')";

  //======================================================================
  //  START SEARCH FUNCTIONALITY
  //======================================================================
    if (!empty($s_keywords)) {
        $sql .= "AND ($s_keywords) ";
    }

    if (!empty($s_category)) {
        $sql .= "AND ($s_category) ";
    }

    if (!empty($s_topic)) {
        $sql .= "AND ($s_topic) ";
    }

    if (!empty($collide_etime) && !empty($collide_stime)) {
        $sql .= "AND NOT ((pc_endTime <= '" . pnVarPrepForStore($collide_stime) . "') OR (pc_startTime >= '" . pnVarPrepForStore($collide_etime) . "')) AND pc_endTime IS NOT NULL ";
    }

    if (!empty($category)) {
        $sql .= "AND (a.pc_catid = '" . pnVarPrepForStore($category) . "') ";
    }

    if (!empty($topic)) {
        $sql .= "AND (a.pc_topic = '" . pnVarPrepForStore($topic) . "') ";
    }

  //======================================================================
  //  Search sort and limitation
  //======================================================================
    if (empty($sort)) {
        $sql .= "GROUP BY a.pc_eid ORDER BY a.pc_startTime ASC";
    } else {
        $sql .= "GROUP BY a.pc_eid ORDER BY a.$sort";
    }

  //======================================================================
  //  END SEARCH FUNCTIONALITY
  //======================================================================
  // echo "<Br />sql: $sql<br />";
    try {
        $result = $conn->executeQuery($sql);
    } catch (Doctrine\DBAL\Exception $e) {
        die(text($e->getMessage()));
    }

  // put the information into an array for easy access
    $events = [];

    $i = 0;
    foreach ($result->iterateNumeric() as $row) {
        // get the results from the query
        // RM include address
        $tmp = [];
        [$tmp['eid'], $tmp['uname'], $tmp['catid'], $tmp['title'], $tmp['time'], $tmp['hometext'], $tmp['eventDate'], $tmp['duration'], $tmp['endDate'], $tmp['startTime'], $tmp['recurrtype'], $tmp['recurrfreq'], $tmp['recurrspec'], $tmp['topic'], $tmp['alldayevent'], $tmp['location'], $tmp['conttel'], $tmp['contname'], $tmp['contemail'], $tmp['website'], $tmp['fee'], $tmp['sharing'], $tmp['prefcatid'], $tmp['catcolor'], $tmp['catname'], $tmp['catdesc'], $tmp['pccattype'], $tmp['pid'], $tmp['aid'], $tmp['provider_name'], $tmp['patient_name'], $tmp['owner_name'], $tmp['patient_address'], $tmp['patient_dob'], $tmp['facility']] = $row;

        // grab the name of the topic
        $topicname = pcGetTopicName($tmp['topic']);
        // get the user id of event's author
        $cuserid = @$nuke_users[strtolower((string) $tmp['uname'])];
        // check the current event's permissions
        // the user does not have permission to view this event
        // if any of the following evaluate as false
        if ($tmp['sharing'] == SHARING_PRIVATE && $cuserid != $userid) {
              continue;
        }

        // add event to the array if we passed the permissions check
        // this is the common information
        $events[$i]['eid']         = $tmp['eid'];
        $events[$i]['uname']       = $tmp['uname'];
        $events[$i]['uid']         = $cuserid;
        $events[$i]['catid']       = $tmp['catid'];
        $events[$i]['time']        = $tmp['time'];
        $events[$i]['eventDate']   = $tmp['eventDate'];
        $events[$i]['duration']    = $tmp['duration'];
        // there has to be a more intelligent way to do this

        @[$events[$i]['duration_hours'], $dmin] = @explode('.', ($tmp['duration'] / 60 / 60));
        $events[$i]['duration_minutes'] = substr(sprintf('%.2f', '.' . 60 * ($dmin / 100)), 2, 2);
        // ''''''''''''''''''''''''''''''''''''''''''''''''''''''''''''''''''''''''''''''''''''''
        $events[$i]['endDate']     = $tmp['endDate'];
        $events[$i]['startTime']   = $tmp['startTime'];
        $events[$i]['recurrtype']  = $tmp['recurrtype'];
        $events[$i]['recurrfreq']  = $tmp['recurrfreq'];
        $events[$i]['recurrspec']  = $tmp['recurrspec'];

        $rspecs = unserialize($tmp['recurrspec'], ['allowed_classes' => false]);
        $events[$i]['event_repeat_freq'] = $rspecs['event_repeat_freq'];
        $events[$i]['event_repeat_freq_type'] = $rspecs['event_repeat_freq_type'];
        $events[$i]['event_repeat_on_num'] = $rspecs['event_repeat_on_num'];
        $events[$i]['event_repeat_on_day'] = $rspecs['event_repeat_on_day'];
        $events[$i]['event_repeat_on_freq'] = $rspecs['event_repeat_on_freq'];

        $events[$i]['topic']       = $tmp['topic'];
        $events[$i]['alldayevent'] = $tmp['alldayevent'];
        $events[$i]['catcolor']    = $tmp['catcolor'];
        $events[$i]['catname']     = $tmp['catname'];
        $events[$i]['catdesc']     = $tmp['catdesc'];
        $events[$i]['pccattype']   = CalendarRenderDataBuilder::categoryTypeToken($tmp['pccattype'] ?? null);
        $events[$i]['pid']         = $tmp['pid'];
        $events[$i]['patient_name'] = $tmp['patient_name'];
        $events[$i]['provider_name'] = $tmp['provider_name'];
        $events[$i]['owner_name']  = $tmp['owner_name'];
        $events[$i]['patient_address'] = $tmp['patient_address']; // RM
        $events[$i]['patient_dob'] = $tmp['patient_dob'];
        $events[$i]['patient_age'] = date("Y") - substr(((string) $tmp['patient_dob']), 0, 4);
        $events[$i]['facility']    = getfacility($tmp['facility']);
        $events[$i]['sharing']     = $tmp['sharing'];
        $events[$i]['prefcatid']   = $tmp['prefcatid'];
        $events[$i]['aid']         = $tmp['aid'];
        $events[$i]['intervals']   = ceil(($tmp['duration'] / 60) / OEGlobalsBag::getInstance()->get('calendar_interval'));
        if ($events[$i]['intervals'] == 0) {
            $events[$i]['intervals'] = 1;
        }

        // is this a public event to be shown as busy?
        if ($tmp['sharing'] == SHARING_BUSY && $cuserid != $userid) {
              // make it not display any information
              $events[$i]['busy_only']   = true; // the hover box shows no patient details
              $events[$i]['title']       = _USER_BUSY_TITLE;
              $events[$i]['hometext']    = _USER_BUSY_MESSAGE;
              $events[$i]['desc']        = _USER_BUSY_MESSAGE;
              $events[$i]['conttel']     = '';
              $events[$i]['contname']    = '';
              $events[$i]['contemail']   = '';
              $events[$i]['website']     = '';
              $events[$i]['fee']         = '';
              $events[$i]['location']    = '';
              $events[$i]['street1']     = '';
              $events[$i]['street2']     = '';
              $events[$i]['city']        = '';
              $events[$i]['state']       = '';
              $events[$i]['postal']      = '';
        } else {
              // As stored, for the hover box to change it from (CalendarHoverCard).
              $events[$i]['comment_raw'] = is_string($tmp['hometext']) ? $tmp['hometext'] : '';
              $display_type = substr((string) $tmp['hometext'], 0, 6);
            if ($display_type === ':text:') {
                $prepFunction = 'pcVarPrepForDisplay';
                $tmp['hometext'] = substr((string) $tmp['hometext'], 6);
            } elseif ($display_type === ':html:') {
                $prepFunction = 'pcVarPrepHTMLDisplay';
                $tmp['hometext'] = substr((string) $tmp['hometext'], 6);
            } else {
                $prepFunction = 'pcVarPrepHTMLDisplay';
            }

                unset($display_type);
                $events[$i]['title']       = $prepFunction($tmp['title']);
                $events[$i]['hometext']    = $prepFunction($tmp['hometext']);
                $events[$i]['desc']        = $events[$i]['hometext'];
                $events[$i]['conttel']     = $prepFunction($tmp['conttel']);
                $events[$i]['contname']    = $prepFunction($tmp['contname']);
                $events[$i]['contemail']   = $prepFunction($tmp['contemail']);
                $events[$i]['website']     = $prepFunction(postcalendar_makeValidURL($tmp['website']));
                $events[$i]['fee']         = $prepFunction($tmp['fee']);
                $loc = is_string($tmp['location']) && $tmp['location'] !== '' ? unserialize($tmp['location'], ['allowed_classes' => false]) : false;
                // Fill in any missing keys with empty strings so every field below resolves.
                $loc = (is_array($loc) ? $loc : []) + [
                    'event_location' => '',
                    'event_street1'  => '',
                    'event_street2'  => '',
                    'event_city'     => '',
                    'event_state'    => '',
                    'event_postal'   => '',
                ];
                $events[$i]['location']   = $prepFunction($loc['event_location']);
                $events[$i]['street1']    = $prepFunction($loc['event_street1']);
                $events[$i]['street2']    = $prepFunction($loc['event_street2']);
                $events[$i]['city']       = $prepFunction($loc['event_city']);
                $events[$i]['state']      = $prepFunction($loc['event_state']);
                $events[$i]['postal']     = $prepFunction($loc['event_postal']);
        }

        $i++;
    }

    $events = PatientService::annotateEventsWithPatientHasPicture($events);

    return $events;
}


/**
 *  postcalendar_userapi_pcQueryEvents
 *  INPUT
 *  $args = Array of values possibly containing:
 *     $provider_id = array of provider ID numbers
 *
 *  Returns an array containing the event's information
 *  @params array(key=>value)
 *  @params string key eventstatus
 *  @params int value -1 == hidden ; 0 == queued ; 1 == approved
 *  @return array $events[][]
 */
function &postcalendar_userapi_pcQueryEvents($args): array
{
    $end = '0000-00-00';
    extract($args);
    $provider_id ??= '';
    $userid ??= 0;
    $nuke_users ??= [];

  // echo "<!-- args = "; print_r($args); echo " -->\n"; // debugging

  // $pc_username = pnVarCleanFromInput('pc_username');
    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    $pc_username = $session->get('pc_username') ?? ''; // from Michael Brinson 2006-09-19
    if (empty($pc_username) || is_array($pc_username)) {
        $pc_username = "__PC_ALL__";
    }

  // echo "DEBUG pc_username: $pc_username \n"; // debugging

    $topic = pnVarCleanFromInput('pc_topic');
    $category = pnVarCleanFromInput('pc_category');
    if (!empty($pc_username) && (strtolower((string) $pc_username) !== 'anonymous')) {
        if ($pc_username == '__PC_ALL__' || $pc_username == -1) {
            $ruserid = -1;
        } else {
            $user = (new UserService())->getIdByUsername($pc_username);
            $ruserid = $user ?: -1;
        }
    }

    $eventstatus ??= 1;

  // sanity check on eventstatus
    if ((int)$eventstatus < -1 || (int)$eventstatus > 1) {
        $eventstatus = 1;
    }

    $start ??= Date_Calc::dateNow('%Y-%m-%d');

    [$sy, $sm, $sd] = explode('-', (string) $start);

    $conn = pnDBGetConn();
    $pntable = pnDBGetTables();
  // link to the events tables
    $table      =  $pntable['postcalendar_events'];
    $cattable   =  $pntable['postcalendar_categories'];

    $sql = "SELECT a.pc_eid,  a.pc_informant, a.pc_catid, " .
    "a.pc_title, a.pc_time, a.pc_hometext, a.pc_eventDate, a.pc_duration, " .
    "a.pc_endDate, a.pc_startTime, a.pc_recurrtype, a.pc_recurrfreq, " .
    "a.pc_recurrspec, a.pc_topic, a.pc_alldayevent, a.pc_location, " .
    "a.pc_conttel, a.pc_contname, a.pc_contemail, a.pc_website, a.pc_fee, " .
    "a.pc_sharing, a.pc_prefcatid, b.pc_catcolor, b.pc_catname, " .
    "b.pc_catdesc, b.pc_cattype, a.pc_pid, a.pc_apptstatus, a.pc_aid, " .
    "concat(u.fname,' ',u.lname) as provider_name, " .
    "concat(pd.lname,', ',pd.fname) as patient_name, " .
    "concat(u.fname, ' ', u.lname) as owner_name, " .
    "CONCAT_WS(CHAR(10), NULLIF(CONCAT_WS(', ', NULLIF(pd.street, ''), NULLIF(pd.street_line_2, '')), ''), NULLIF(CONCAT_WS(', ', NULLIF(pd.city, ''), NULLIF(CONCAT_WS(' ', NULLIF(pd.state, ''), NULLIF(pd.postal_code, '')), '')), '')) as patient_address," .
    "DOB as patient_dob, a.pc_facility, pd.pubpid, a.pc_gid, " .
    "tg.group_name, tg.group_type, tg.group_status " .
    "FROM $table AS a " .
    "LEFT JOIN $cattable AS b ON b.pc_catid = a.pc_catid " .
    "LEFT JOIN users as u ON a.pc_aid = u.id " .
    "LEFT JOIN patient_data as pd ON a.pc_pid = pd.pid " .
    "LEFT JOIN therapy_groups as tg ON a.pc_gid = tg.group_id " .
    "WHERE  a.pc_eventstatus = '" . pnVarPrepForStore($eventstatus) . "' " .
    "AND ((a.pc_endDate >= '" . pnVarPrepForStore($start) . "' AND a.pc_eventDate <= '" . pnVarPrepForStore($end) . "') OR " .
    "(a.pc_endDate IS NULL AND a.pc_eventDate >= '" . pnVarPrepForStore($start) . "' AND " .
    "a.pc_eventDate <= '" . pnVarPrepForStore($end) . "')) ";

    // Custom filtering
    $calFilterEvent = new CalendarFilterEvent();
    $calFilterEvent = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch($calFilterEvent, CalendarFilterEvent::EVENT_HANDLE);
    $calFilter = $calFilterEvent->getCustomWhereFilter();
    $sql .= " AND $calFilter ";

  //==================================
  // FACILITY FILTERING (lemonsoftware)(CHEMED)
    $sessionPcFacility = $session->get('pc_facility');
    if ($sessionPcFacility) {
            $pc_facility = $sessionPcFacility;
            $sql .= " AND a.pc_facility = '" . pnVarPrepForStore($pc_facility) . "' "; /*
                      AND u.facility_id = $pc_facility
                      AND u2.facility_id = $pc_facility "; */
    } elseif (!empty($pc_facility)) {
        // pc_facility could be provided in the search arguments -- JRM March 2008
        $sql .= " AND a.pc_facility = '" . pnVarPrepForStore($pc_facility) . "' "; /*.
                " AND u.facility_id = $pc_facility".
                " AND u2.facility_id = $pc_facility "; */
    }

  // EOS FACILITY FILTERING (lemonsoftware)
  //==================================


  // The above 3 lines replaced these:
  //   AND (a.pc_endDate >= '$start' OR a.pc_endDate IS NULL)
  //   AND a.pc_eventDate <= '$end' ";

    if (!empty($providerID)) {
        $ruserid = $providerID;
    }

  // eliminate ruserid if we're trying to query by provider_id -- JRM
    if (!empty($provider_id)) {
        unset($ruserid);
    }

    if (isset($ruserid)) {
        // get all events for the specified username
        if ($ruserid == -1) {
            $sql .= "AND (a.pc_sharing = '" . pnVarPrepForStore(SHARING_BUSY) . "' ";
            $sql .= "OR a.pc_sharing = '" . pnVarPrepForStore(SHARING_PUBLIC) . "') ";
        } else {
            $sql .= "AND a.pc_aid IN (0, " . pnVarPrepForStore($ruserid) . ") ";
        }
    } elseif (!empty($provider_id)) {
        // get all events for a variety of provider IDs -- JRM
        if ($provider_id[0] != "_ALL_") {
            /**add all the events from the clinic provider id = 0*/
            $provider_id_esc = [];
            foreach ($provider_id as $prov_id) {
                $provider_id_esc[] = "'" . pnVarPrepForStore($prov_id) . "'";
            }
            $sql .= "AND a.pc_aid in (0," . implode(",", $provider_id_esc) . ") ";
        }
    } else {
        // get all events for logged in user plus global events
        $sql .= "AND (a.pc_aid IN (0," . pnVarPrepForStore($session->get('authUserID')) . ") OR a.pc_sharing = '" . pnVarPrepForStore(SHARING_GLOBAL) . "') ";
    }

  //======================================================================
  //  START SEARCH FUNCTIONALITY
  //======================================================================
    if (!empty($s_keywords)) {
        $sql .= "AND ($s_keywords) ";
    }

    if (!empty($s_category)) {
        $sql .= "AND ($s_category) ";
    }

    if (!empty($s_topic)) {
        $sql .= "AND ($s_topic) ";
    }

    if (!empty($category)) {
        $sql .= "AND (a.pc_catid = '" . pnVarPrepForStore($category) . "') ";
    }

    if (!empty($topic)) {
        $sql .= "AND (a.pc_topic = '" . pnVarPrepForStore($topic) . "') ";
    }

  //======================================================================
  //  Search sort and limitation
  //======================================================================
    if (empty($sort)) {
        $sql .= "GROUP BY a.pc_eid ORDER BY a.pc_time DESC";
    } else {
        $sql .= "GROUP BY a.pc_eid ORDER BY a.$sort";
    }

  //======================================================================
  //  END SEARCH FUNCTIONALITY
  //======================================================================
  // echo "<br />sq: $sql<br />";

  // echo "<!-- " . $sql . " -->\n"; // debugging

    try {
        $result = $conn->executeQuery($sql);
    } catch (Doctrine\DBAL\Exception $e) {
        die(text($e->getMessage()));
    }

  // put the information into an array for easy access
    $events = [];

  // Facilities number in the handful, and every event needs one; fetch the set
  // once rather than per event.
    $facilityRows = [];
    foreach (QueryUtils::fetchRecords("SELECT id, name FROM facility") as $facilityRow) {
        $facilityId = $facilityRow['id'] ?? null;
        if (is_numeric($facilityId)) {
            $facilityRows[(int) $facilityId] = $facilityRow;
        }
    }

    $i = 0;
    foreach ($result->iterateNumeric() as $row) {
        // WHY are we using an array for intermediate storage???  -- Rod

        // get the results from the query
        $tmp = [];
        [
            $tmp['eid'],
            $tmp['uname'],
            $tmp['catid'],
            $tmp['title'],
            $tmp['time'],
            $tmp['hometext'],
            $tmp['eventDate'],
            $tmp['duration'],
            $tmp['endDate'],
            $tmp['startTime'],
            $tmp['recurrtype'],
            $tmp['recurrfreq'],
            $tmp['recurrspec'],
            $tmp['topic'],
            $tmp['alldayevent'],
            $tmp['location'],
            $tmp['conttel'],
            $tmp['contname'],
            $tmp['contemail'],
            $tmp['website'],
            $tmp['fee'],
            $tmp['sharing'],
            $tmp['prefcatid'],
            $tmp['catcolor'],
            $tmp['catname'],
            $tmp['catdesc'],
            $tmp['pccattype'],
            $tmp['pid'],
            $tmp['apptstatus'],
            $tmp['aid'],
            $tmp['provider_name'],
            $tmp['patient_name'],
            $tmp['owner_name'],
            $tmp['patient_address'],
            $tmp['patient_dob'],
            // RM
            $tmp['facility'],
            $tmp['pubpid'],
            $tmp['gid'],
            $tmp['group_name'],
            $tmp['group_type'],
            $tmp['group_status'],
        ] = $row;

        // grab the name of the topic
        $topicname = pcGetTopicName($tmp['topic']);
        // get the user id of event's author
        $cuserid = !empty($nuke_users) ? @$nuke_users[strtolower((string) $tmp['uname'])] : '';
        // check the current event's permissions
        // the user does not have permission to view this event
        // if any of the following evaluate as false
        if ($tmp['sharing'] == SHARING_PRIVATE && $cuserid != $userid) {
              continue;
        }

        // add event to the array if we passed the permissions check
        // this is the common information

        $events[$i]['eid']         = $tmp['eid'];
        $events[$i]['uname']       = $tmp['uname'];
        $events[$i]['uid']         = $cuserid;
        $events[$i]['catid']       = $tmp['catid'];
        $events[$i]['time']        = $tmp['time'];
        $events[$i]['eventDate']   = $tmp['eventDate'];
        $events[$i]['duration']    = $tmp['duration'];
        $events[$i]['duration_hours'] = floor($tmp['duration'] / 3600);
        $dmin = floor(($tmp['duration'] / 60) % 60);
        $events[$i]['duration_minutes'] = substr(sprintf('%.2f', '.' . 60 * ($dmin / 100)), 2, 2);
        $events[$i]['endDate']     = $tmp['endDate'];
        $events[$i]['startTime']   = $tmp['startTime'];
        $events[$i]['recurrtype']  = $tmp['recurrtype'];
        $events[$i]['recurrfreq']  = $tmp['recurrfreq'];
        $events[$i]['recurrspec']  = $tmp['recurrspec'];
        $events[$i]['topic']       = $tmp['topic'];
        $events[$i]['alldayevent'] = $tmp['alldayevent'];
        $events[$i]['catcolor']    = $tmp['catcolor'];
        // Modified 06-2009 by BM to translate the category if applicable
        $events[$i]['catname']     = xl_appt_category($tmp['catname']);
        $events[$i]['catdesc']     = $tmp['catdesc'];
        $events[$i]['pccattype']   = CalendarRenderDataBuilder::categoryTypeToken($tmp['pccattype'] ?? null);
        $events[$i]['pid']         = $tmp['pid'];
        $events[$i]['apptstatus']  = $tmp['apptstatus'];
        $events[$i]['pubpid']      = $tmp['pubpid'];
        $events[$i]['patient_name'] = $tmp['patient_name'];
        $events[$i]['provider_name'] = $tmp['provider_name'];
        $events[$i]['owner_name']  = $tmp['owner_name'];
        $events[$i]['patient_address'] = $tmp['patient_address']; // RM
        $events[$i]['patient_dob'] = $tmp['patient_dob'];
        $events[$i]['patient_age'] = getPatientAge($tmp['patient_dob']);
        $events[$i]['facility_row'] = is_numeric($tmp['facility'])
            ? ($facilityRows[(int) $tmp['facility']] ?? null)
            : null;
        $events[$i]['sharing']     = $tmp['sharing'];
        $events[$i]['prefcatid']   = $tmp['prefcatid'];
        $events[$i]['aid']         = $tmp['aid'];
        $events[$i]['topictext']   = $topicname;
        $events[$i]['intervals']   = ceil(($tmp['duration'] / 60) / OEGlobalsBag::getInstance()->get('calendar_interval'));
        if ($events[$i]['intervals'] == 0) {
            $events[$i]['intervals'] = 1;
        }

        // is this a public event to be shown as busy?
        if ($tmp['sharing'] == SHARING_BUSY && $cuserid != $userid) {
              // make it not display any information
              $events[$i]['busy_only']   = true; // the hover box shows no patient details
              $events[$i]['title']       = _USER_BUSY_TITLE;
              $events[$i]['hometext']    = _USER_BUSY_MESSAGE;
              $events[$i]['desc']        = _USER_BUSY_MESSAGE;
              $events[$i]['conttel']     = '';
              $events[$i]['contname']    = '';
              $events[$i]['contemail']   = '';
              $events[$i]['website']     = '';
              $events[$i]['fee']         = '';
              $events[$i]['location']    = '';
              $events[$i]['street1']     = '';
              $events[$i]['street2']     = '';
              $events[$i]['city']        = '';
              $events[$i]['state']       = '';
              $events[$i]['postal']      = '';
        } else {
              // As stored, for the hover box to change it from (CalendarHoverCard).
              $events[$i]['comment_raw'] = is_string($tmp['hometext']) ? $tmp['hometext'] : '';
              $display_type = substr((string) $tmp['hometext'], 0, 6);
            if ($display_type === ':text:') {
                $prepFunction = 'pcVarPrepForDisplay';
                $tmp['hometext'] = substr((string) $tmp['hometext'], 6);
            } elseif ($display_type === ':html:') {
                $prepFunction = 'pcVarPrepHTMLDisplay';
                $tmp['hometext'] = substr((string) $tmp['hometext'], 6);
            } else {
                $prepFunction = 'pcVarPrepHTMLDisplay';
            }

                unset($display_type);
                $events[$i]['title']       = $prepFunction($tmp['title']);
                $events[$i]['hometext']    = $prepFunction($tmp['hometext']);
                $events[$i]['desc']        = $events[$i]['hometext'];
                $events[$i]['conttel']     = $prepFunction($tmp['conttel']);
                $events[$i]['contname']    = $prepFunction($tmp['contname']);
                $events[$i]['contemail']   = $prepFunction($tmp['contemail']);
                $events[$i]['website']     = $prepFunction(postcalendar_makeValidURL($tmp['website']));
                $events[$i]['fee']         = $prepFunction($tmp['fee']);
                $loc = is_string($tmp['location']) && $tmp['location'] !== '' ? unserialize($tmp['location'], ['allowed_classes' => false]) : false;
                // Fill in any missing keys with empty strings so every field below resolves.
                $loc = (is_array($loc) ? $loc : []) + [
                    'event_location' => '',
                    'event_street1'  => '',
                    'event_street2'  => '',
                    'event_city'     => '',
                    'event_state'    => '',
                    'event_postal'   => '',
                ];
                $events[$i]['location']   = $prepFunction($loc['event_location']);
                $events[$i]['street1']    = $prepFunction($loc['event_street1']);
                $events[$i]['street2']    = $prepFunction($loc['event_street2']);
                $events[$i]['city']       = $prepFunction($loc['event_city']);
                $events[$i]['state']      = $prepFunction($loc['event_state']);
                $events[$i]['postal']     = $prepFunction($loc['event_postal']);
        }

        $events[$i]['gid']          = $tmp['gid'];
        $events[$i]['group_name']   = $tmp['group_name'];
        $events[$i]['group_type']   = $tmp['group_type'];
        $events[$i]['group_status'] = $tmp['group_status'];

        $i++;
    }

  // Counselors are the providers assigned to the appointment -- the same source
  // the pre-Twig template used, where each was resolved with its own query. Only
  // group events display them, so only those are resolved, in one query.
    $groupEventIds = [];
    foreach ($events as $event) {
        $eid = $event['eid'] ?? null;
        $gid = $event['gid'] ?? null;
        if (is_numeric($eid) && is_numeric($gid) && (int) $gid > 0) {
            $groupEventIds[(int) $eid] = (int) $eid;
        }
    }

    $counselorsByEvent = [];
    if ($groupEventIds !== []) {
        $placeholders = implode(',', array_fill(0, count($groupEventIds), '?'));
        $counselorRows = QueryUtils::fetchRecords(
            "SELECT e.pc_eid, CONCAT(u.fname, '   ', u.lname) AS counselor_name "
            . "FROM openemr_postcalendar_events AS e "
            . "JOIN openemr_postcalendar_events AS sib "
            . "ON (e.pc_multiple > 0 AND sib.pc_multiple = e.pc_multiple) "
            . "OR (e.pc_multiple = 0 AND sib.pc_eid = e.pc_eid) "
            . "JOIN users AS u ON u.id = sib.pc_aid "
            . "WHERE e.pc_eid IN ($placeholders) "
            . "ORDER BY e.pc_eid, sib.pc_eid",
            array_values($groupEventIds),
        );
        foreach ($counselorRows as $counselorRow) {
            $counselorEventId = $counselorRow['pc_eid'] ?? null;
            $counselorName = $counselorRow['counselor_name'] ?? null;
            if (is_numeric($counselorEventId) && is_string($counselorName)) {
                // The legacy template appended this separator after every name,
                // including a trailing one; preserved so output is unchanged.
                $counselorsByEvent[(int) $counselorEventId] ??= '';
                $counselorsByEvent[(int) $counselorEventId] .= $counselorName . " \n ";
            }
        }
    }

    foreach ($events as $index => $event) {
        $eid = $event['eid'] ?? null;
        $events[$index]['group_counselors_text'] = is_numeric($eid)
            ? ($counselorsByEvent[(int) $eid] ?? '')
            : '';
    }

    $events = PatientService::annotateEventsWithPatientHasPicture($events);

    return $events;
}


function getBlockTime($time): string
{

    if ($time == 0 || strlen((string) $time) == 0) {
        return "all_day";
    }

    $ts = strtotime((string) $time);
    $half = 0;
    $minutes = date("i", $ts);
    $hour = date("H", $ts);
    if ($minutes >= 30) {
        $half = 1;
    }

    $blocknum = (($hour * 2) + $half);
    return strval($blocknum);
}

/*==========================
 * Gather up all the Events matching the arguments
 * Arguments can be:
 *  start = starting date in m/d/Y format
 *  end = ending date in m/d/Y format
 *  viewtype = day|week|month|year
 *  provider_id = array of numeric IDs  <-- specified by JRM
 *========================== */
function &postcalendar_userapi_pcGetEvents($args)
{
    $s_keywords = $s_category = $s_topic = '';
    extract($args);
    $viewtype ??= '';
    $provider_id ??= '';
    $event_status ??= null;
    $stime ??= '';
    $etime ??= '';
    $patient_id ??= 0;

    $date = postcalendar_getDate();
    $cy = substr($date, 0, 4);
    $cm = substr($date, 4, 2);
    $cd = substr($date, 6, 2);
    if (isset($start) && isset($end)) {
        // parse start date
        [$sm, $sd, $sy] = explode('/', $start);
        // parse end date
        [$em, $ed, $ey] = explode('/', $end);

        $s = (int) "$sy$sm$sd";
        if ($s > $date) {
            $cy = $sy;
            $cm = $sm;
            $cd = $sd;
        }

        $start_date = Date_Calc::dateFormat($sd, $sm, $sy, '%Y-%m-%d');
        $end_date = Date_Calc::dateFormat($ed, $em, $ey, '%Y-%m-%d');
    } else {
        // missing start OR end date, set them to the current date
        $sm = $em = $cm;
        $sd = $ed = $cd;
        $sy = $cy;
        $ey = $cy + 2;
        $start_date = $sy . '-' . $sm . '-' . $sd;
        $end_date = $ey . '-' . $em . '-' . $ed;
    }

    if (!empty($faFlag) && !isset($events)) {
        $a = ['faFlag' => true,'start' => $start_date,'end' => $end_date,'s_keywords' => $s_keywords,'s_category' => $s_category,'s_topic' => $s_topic,'viewtype' => $viewtype, 'provider_id' => $provider_id, 'event_status' => $event_status];
        $events = pnModAPIFunc(__POSTCALENDAR__, 'user', '<strong></strong>pcQueryEventsFA', $a);
    } elseif (!empty($collideFlag) && !isset($events)) {
        $a = ['collideFlag' => true,'start' => $start_date,'end' => $end_date, 'provider_id' => $provider_id, 'collide_stime' => $stime, 'collide_etime' => $etime];
        $events = pnModAPIFunc(__POSTCALENDAR__, 'user', 'pcQueryEventsFA', $a);
    } elseif (!empty($listappsFlag) && !isset($events)) {
        $a = ['listappsFlag' => true,'start' => $start_date,'end' => $end_date, 'patient_id' => $patient_id, 's_keywords' => $s_keywords];
        $events = pnModAPIFunc(__POSTCALENDAR__, 'user', 'pcQueryEvents', $a);
    } elseif (!isset($events)) {
        $s_keywords ??= '';

        $providerID ??= '';

        $a = ['start' => $start_date,'end' => $end_date,'s_keywords' => $s_keywords,'s_category' => $s_category,'s_topic' => $s_topic,'viewtype' => ($viewtype ?? null), "sort" => "pc_startTime ASC, a.pc_duration ASC ",'providerID' => $providerID, 'provider_id' => $provider_id];
        $events = pnModAPIFunc(__POSTCALENDAR__, 'user', 'pcQueryEvents', $a);
    }

    //==============================================================
    //  Here we build an array consisting of the date ranges
    //  specific to the current view.  This array is then
    //  used to build the calendar display.
    //==============================================================
    $days = [];
    $sday = Date_Calc::dateToDays($sd, $sm, $sy);
    $eday = Date_Calc::dateToDays($ed, $em, $ey);
    for ($cday = $sday; $cday <= $eday; $cday++) {
        $d = Date_Calc::daysToDate($cday, '%d');
        $m = Date_Calc::daysToDate($cday, '%m');
        $y = Date_Calc::daysToDate($cday, '%Y');
        $store_date = Date_Calc::dateFormat($d, $m, $y, '%Y-%m-%d');
        $days[$store_date] = [];
    }

    $days = calculateEvents($days, $events, ($viewtype ?? null));

    $event = new CalendarUserGetEventsFilter();
    $event->setEventsByDays($days);
    $event->setViewType($viewtype);
    $event->setKeywords($s_keywords);
    $event->setCategory($s_category);
    $event->setStartDate($start_date);
    $event->setEndDate($end_date);
    $event->setProviderID($providerID ?? $provider_id ?? null);

    $result = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch($event, CalendarUserGetEventsFilter::EVENT_NAME);
    $eventsByDays = $result->getEventsByDays();
    return $eventsByDays;
}

/**
 * Fill the requested days with events, including a repeat series.
 *
 * @return mixed[]
 */
function calculateEvents($days, $events, $viewtype): array
{
    if (!is_array($days) || !is_array($events)) {
        return [];
    }
  //
    $date = postcalendar_getDate();
    $cy = substr($date, 0, 4);
    $cm = substr($date, 4, 2);
    $cd = substr($date, 6, 2);

  // here the start_date value is set to whatever comes in
  // on postcalendar_getDate() which is not always the first
  // date of the days array -- JRM
    $start_date = "$cy-$cm-$cd";

  // here we've made the start_date equal to the first date
  // of the days array, makes sense, right? -- JRM
    $days_keys = array_keys($days);
    $start_date = $days_keys[0];
    $day_number = count($days_keys);

  // Optimization of the stop date to not be much later than required.
    $tmpsecs = strtotime((string) $start_date);
    if ($viewtype == 'day') {
        $tmpsecs +=  3 * 24 * 3600;
    } elseif ($viewtype == 'week') {
        $tmpsecs +=  9 * 24 * 3600;
    } elseif ($viewtype == 'month') {
        if ($day_number > 35) {
            $tmpsecs = strtotime("+41 days", $tmpsecs); // Added for 6th row by epsdky 2017
        } else {
            $tmpsecs = strtotime("+34 days", $tmpsecs);
        }
    } else {
        $tmpsecs += 367 * 24 * 3600;
    }

    $last_date = date('Y-m-d', $tmpsecs);

    foreach ($events as $event) {
        // get the name of the topic
        $topicname = pcGetTopicName($event['topic']);

        $eventD = $event['eventDate'];
        $eventS = $event['startTime'];

        switch ($event['recurrtype']) {
            //==============================================================
            //  Events that do not repeat only have a startday
            //==============================================================
            case NO_REPEAT:
                $eventDateKey = $event['eventDate'] ?? null;
                if (!is_string($eventDateKey)) {
                    break;
                }
                if (isset($days[$eventDateKey])) {
                    $days[$eventDateKey][] = $event;
                    if ($viewtype == "week") {
                        // echo "non repeating date eventdate: $eventD  startime:$eventS block #: " . getBlockTime($eventS) ."<br />";
                        fillBlocks($eventDateKey, $days);
                        // echo "for $eventD loading " . getBlockTime($eventS) . "<br /><br />";
                        $gbt = getBlockTime($eventS);
                        $days[$eventDateKey]['blocks'][$gbt][$eventDateKey][] = $event;
                        // echo "event is: " . print_r($days[$eventD]['blocks'][$gbt],true) . " <br />";
                        // echo "begin printing blocks for $eventD<br />";
                        // print_r($days[$eventD]['blocks']);
                        // echo "end printing blocks<br />";
                    }
                }
                break;

            //==============================================================
            //  Find events that repeat at a certain frequency
            //  Every,Every Other,Every Third,Every Fourth
            //  Day,Week,Month,Year,MWF,TR,M-F,SS
            //==============================================================
            case REPEAT:
            case REPEAT_DAYS:
                // Stop date selection code modified and moved here by epsdky 2017 (details in commit)
                $stop = $last_date > $event['endDate'] ? $event['endDate'] : $last_date;

                [$esY, $esM, $esD] = explode('-', (string) $event['eventDate']);
                $event_recurrspec = @unserialize($event['recurrspec'], ['allowed_classes' => false]);

                if (checkEvent($event['recurrtype'], $event_recurrspec)) {
                    break;
                }

                $rfreq = $event_recurrspec['event_repeat_freq'];
                $rtype = $event_recurrspec['event_repeat_freq_type'];
                $exdate = $event_recurrspec['exdate']; // this attribute follows the iCalendar spec http://www.ietf.org/rfc/rfc2445.txt

                // we should bring the event up to date to make this a tad bit faster
                // any ideas on how to do that, exactly??? dateToDays probably.
                $nm = $esM;
                $ny = $esY;
                $nd = $esD;
                $occurance = Date_Calc::dateFormat($nd, $nm, $ny, '%Y-%m-%d');
                while ($occurance < $start_date) {
                    $nextOccurance = \OpenEMR\Common\Calendar\RepeatAdvance::nextDate($nd, $nm, $ny, $rfreq, $rtype, $occurance);
                    if ($nextOccurance === null) {
                        $occurance = null;
                        break;
                    }
                    $occurance = $nextOccurance;
                    [$ny, $nm, $nd] = explode('-', $occurance);
                }

                while ($occurance !== null && $occurance <= $stop) {
                    if (isset($days[$occurance])) {
                        // check for date exceptions before pushing the event into the days array -- JRM
                        $excluded = false;
                        if (isset($exdate)) {
                            foreach (explode(",", (string) $exdate) as $exception) {
                                // occurrence format == yyyy-mm-dd
                                // exception format == yyyymmdd
                                if (preg_replace("/-/", "", $occurance) == $exception) {
                                    $excluded = true;
                                }
                            }
                        }

                        // push event into the days array
                        if ($excluded == false) {
                            $days[$occurance][] = $event;
                        }

                        if ($viewtype == "week") {
                            fillBlocks($occurance, $days);
                            // echo "for $occurance loading " . getBlockTime($eventS) . "<br /><br />";
                            $gbt = getBlockTime($eventS);
                            $dayRow = $days[$occurance] ?? null;
                            if (!is_array($dayRow)) {
                                $dayRow = [];
                            }
                            $blocks = $dayRow['blocks'] ?? null;
                            if (!is_array($blocks)) {
                                $blocks = [];
                            }
                            $slot = $blocks[$gbt] ?? null;
                            if (!is_array($slot)) {
                                $slot = [];
                            }
                            $listed = $slot[$occurance] ?? null;
                            if (!is_array($listed)) {
                                $listed = [];
                            }
                            $listed[] = $event;
                            $slot[$occurance] = $listed;
                            $blocks[$gbt] = $slot;
                            $dayRow['blocks'] = $blocks;
                            $days[$occurance] = $dayRow;
                            // echo "begin printing blocks for $eventD<br />";
                            // print_r($days[$occurance]['blocks']);
                            // echo "end printing blocks<br />";
                        }
                    }

                    $nextOccurance = \OpenEMR\Common\Calendar\RepeatAdvance::nextDate($nd, $nm, $ny, $rfreq, $rtype, $occurance);
                    if ($nextOccurance === null) {
                        break;
                    }
                    $occurance = $nextOccurance;
                    [$ny, $nm, $nd] = explode('-', $occurance);
                }
                break;

            //==============================================================
            //  Find events that repeat on certain parameters
            //  On 1st,2nd,3rd,4th,Last
            //  Sun,Mon,Tue,Wed,Thu,Fri,Sat
            //  Every N Months
            //==============================================================
            case REPEAT_ON:
                // Stop date selection code modified and moved here by epsdky 2017 (details in commit)
                $stop = $last_date > $event['endDate'] ? $event['endDate'] : $last_date;

                [$esY, $esM, $esD] = explode('-', (string) $event['eventDate']);
                $event_recurrspec = @unserialize($event['recurrspec'], ['allowed_classes' => false]);

                if (checkEvent($event['recurrtype'], $event_recurrspec)) {
                    break;
                }

                $rfreq = $event_recurrspec['event_repeat_on_freq'];
                $rnum  = $event_recurrspec['event_repeat_on_num'];
                $rday  = $event_recurrspec['event_repeat_on_day'];
                $exdate = $event_recurrspec['exdate']; // this attribute follows the iCalendar spec http://www.ietf.org/rfc/rfc2445.txt

                //==============================================================
                //  Populate - Enter data into the event array
                //==============================================================
                $nm = $esM;
                $ny = $esY;
                $nd = $esD;

                if (isset($event_recurrspec['rt2_pf_flag']) && $event_recurrspec['rt2_pf_flag']) {
                    $nd = 1; // Added by epsdky 2016.
                }

                // $nd will sometimes be 29, 30 or 31 and if used in the mktime functions
                // below a problem with overflow will occur so it is set to 1 to prevent this.
                // (for rt2 appointments set prior to fix it remains unchanged). This can be done
                // since $nd has no influence past the mktime functions - epsdky 2016.

                // make us current
                $monthWalk = true;
                while ($ny < $cy) {
                    $nextMonth = \OpenEMR\Common\Calendar\RepeatAdvance::nextMonth($ny, $nm, $nd, $rfreq, sprintf('%04d-%02d', (int) $ny, (int) $nm));
                    if ($nextMonth === null) {
                        $monthWalk = false;
                        break;
                    }
                    [$ny, $nm, $nd] = explode('-', $nextMonth);
                }

                // populate the event array
                while ($monthWalk && $ny <= $cy) {
                    $occurance = \OpenEMR\Common\Calendar\RepeatAdvance::onDate($rnum, $rday, $nm, $ny);

                    if (is_string($occurance) && isset($days[$occurance]) && $occurance <= $stop) {
                        // check for date exceptions before pushing the event into the days array -- JRM
                        $excluded = false;
                        if (isset($exdate)) {
                            foreach (explode(",", (string) $exdate) as $exception) {
                                // occurrence format == yyyy-mm-dd
                                // exception format == yyyymmdd
                                if (preg_replace("/-/", "", $occurance) == $exception) {
                                    $excluded = true;
                                }
                            }
                        }

                        // push event into the days array
                        if ($excluded == false) {
                            $days[$occurance][] = $event;
                        }

                        if ($viewtype == "week") {
                            fillBlocks($occurance, $days);
                            // echo "for $occurance loading " . getBlockTime($eventS) . "<br /><br />";
                            $gbt = getBlockTime($eventS);
                            $days[$occurance]['blocks'][$gbt][$occurance][] = $event;
                        }
                    }

                    $nextMonth = \OpenEMR\Common\Calendar\RepeatAdvance::nextMonth($ny, $nm, $nd, $rfreq, sprintf('%04d-%02d', (int) $ny, (int) $nm));
                    if ($nextMonth === null) {
                        break;
                    }
                    [$ny, $nm, $nd] = explode('-', $nextMonth);
                }
                break;
        } // <- end of switch($event['recurrtype'])
    } // <- end of foreach($events as $event)
    return $days;
}

function fillBlocks($td, $ar): void
{
    if (!is_array($ar) || (!is_string($td) && !is_int($td))) {
        return;
    }
    $td = (string) $td;
    if ($td !== '' && !isset($ar[$td]['blocks'])) {
            $ar[$td]['blocks'] = [];
        for ($j = 0; $j < 48; $j++) {
            $ar[$td]['blocks'][strval($j)] = [];
        }

            $ar[$td]['blocks']["all_day"] = [];
    }
}
