<?php

/**
 * PostCalendar module version
 *
 * Part of PostCalendar, an events calendar module for PostNuke.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    The PostCalendar Team
 * @copyright Copyright (c) 2002 The PostCalendar Team <http://postcalendar.tv>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU General Public License 2 or later
 */

$modversion['name']             = 'PostCalendar';
$modversion['id']               = '44';
$modversion['version']          = '4.0.0';
$modversion['description']      = 'PostNuke Calendar Module Modified for OpenEMR';
$modversion['official']         = 0;
$modversion['author']           = 'The PostCalendar Team & Pennington Firm';
$modversion['contact']          = 'http://www.pennfirm.com';
$modversion['admin']            = 1;
$modversion['securityschema']   = ['PostCalendar::Event'    => 'Event Title::Event ID',
                                        'PostCalendar::Category' => 'Category Name::Category ID',
                                        'PostCalendar::Topic'    => 'Topic Name::Topic ID',
                                        'PostCalendar::User'     => 'User Name::User ID',
                                        'PostCalendar::'         => '::'];
