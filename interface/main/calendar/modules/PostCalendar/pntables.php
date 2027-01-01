<?php

/**
 * PostCalendar table definitions
 *
 * Part of PostCalendar, an events calendar module for PostNuke.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    The PostCalendar Team
 * @copyright Copyright (c) 2002 The PostCalendar Team <http://postcalendar.tv>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU General Public License 2 or later
 */

/**
 * This function is called internally by the core whenever the module is
 * loaded.  It adds in the information
 */
function postcalendar_pntables(): array
{
    // Initialise table array
    $pntable = [];
    $prefix = pnConfigGetVar('prefix');
    // The variable is absent on a misconfigured site, where pnConfigGetVar
    // returns false and the concatenations below would coerce it to '' anyway.
    if (!is_string($prefix)) {
        $prefix = '';
    }
    //$prefix = 'Rogue';

    $pc_events = $prefix . '_postcalendar_events';
    $pntable['postcalendar_events'] = $pc_events;
    $pntable['postcalendar_events_column'] = [
        'eid'           => 'pc_eid',
        'catid'         => 'pc_catid',
        'lid'           => 'pc_lid',
        'aid'           => 'pc_aid',
        'title'         => 'pc_title',
        'time'          => 'pc_time',
        'hometext'      => 'pc_hometext',
        'comments'      => 'pc_comments',
        'counter'       => 'pc_counter',
        'topic'         => 'pc_topic',
        'informant'     => 'pc_informant',
        'eventDate'     => 'pc_eventDate',
        'duration'      => 'pc_duration',
        'endDate'       => 'pc_endDate',
        'recurrtype'    => 'pc_recurrtype',
        'recurrspec'    => 'pc_recurrspec',
        'recurrfreq'    => 'pc_recurrfreq',
        'startTime'     => 'pc_startTime',
        'endTime'       => 'pc_endTime',
        'alldayevent'   => 'pc_alldayevent',
        'location'      => 'pc_location',
        'conttel'       => 'pc_conttel',
        'contname'      => 'pc_contname',
        'contemail'     => 'pc_contemail',
        'website'       => 'pc_website',
        'fee'           => 'pc_fee',
        'eventstatus'   => 'pc_eventstatus',
        'sharing'       => 'pc_sharing',
        'language'      => 'pc_language'
        ];

    // @since version 3.1
    // new category table
    $pc_categories = $prefix . '_postcalendar_categories';
    $pntable['postcalendar_categories'] = $pc_categories;
    $pntable['postcalendar_categories_column'] = [
        'catid'         => 'pc_catid',
        'catname'       => 'pc_catname',
        'catcolor'      => 'pc_catcolor',
        'catdesc'       => 'pc_catdesc',
        'recurrtype'    =>  'pc_recurrtype',
        'recurrspec'    =>  'pc_recurrspec',
        'recurrfreq'    =>  'pc_recurrfreq',
        'duration'      =>  'pc_duration',
        'limit'         =>  'pc_dailylimit'
        ];
    return $pntable;
}
