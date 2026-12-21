<?php

/**
 * File: $Id$ $Name$
 * POST-NUKE Content Management System
 * http://www.postnuke.com/
 * Based on:
 * Thatware - http://thatware.org/
 * PHP-NUKE Web Portal System - http://phpnuke.org/
 * LICENSE
 *
 * To read the license please visit http://www.gnu.org/copyleft/gpl.html
 * Original Author of file:
 * Purpose of file:
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2001 by the Post-Nuke Development Team.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/** @var array<string,string> $pnconfig */
$prefix = $pnconfig['prefix'] ?? '';

$pntable = [];

$module_vars = $prefix . '_module_vars';
$pntable['module_vars'] = $module_vars;
$pntable['module_vars_column'] =  ['id'      => $module_vars . '.pn_id',
                                        'modname' => $module_vars . '.pn_modname',
                                        'name'    => $module_vars . '.pn_name',
                                        'value'   => $module_vars . '.pn_value'];

$modules = $prefix . '_modules';
$pntable['modules'] = $modules;
$pntable['modules_column'] =  ['id'            => $modules . '.pn_id',
                                    'name'          => $modules . '.pn_name',
                                    'type'          => $modules . '.pn_type',
                                    'displayname'   => $modules . '.pn_displayname',
                                    'description'   => $modules . '.pn_description',
                                    'regid'         => $modules . '.pn_regid',
                                    'directory'     => $modules . '.pn_directory',
                                    'version'       => $modules . '.pn_version',
                                    'admin_capable' => $modules . '.pn_admin_capable',
                                    'user_capable'  => $modules . '.pn_user_capable',
                                    'state'         => $modules . '.pn_state'];
