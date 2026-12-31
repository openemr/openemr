<?php

/**
 * Shared setup for the phpGACL admin pages: settings, API object and Smarty.
 *
 * phpGACL - Generic Access Control List
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 *
 * This library is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the GNU
 * Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public
 * License along with this library; if not, write to the Free Software
 * Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA
 *
 * For questions, help, comments, discussion, etc., please join the
 * phpGACL mailing list. http://sourceforge.net/mail/?group_id=57103
 *
 * You may contact the author of phpGACL by e-mail at:
 * ipso@snappymail.ca
 *
 * The latest version of phpGACL can be obtained from:
 * http://phpgacl.sourceforge.net/
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2002 Mike Benoit
 * @license   https://www.gnu.org/licenses/old-licenses/lgpl-2.1.html GNU Lesser General Public License 2.1
 */

// Include standard libraries/classes
require_once(__DIR__ . '/../../vendor/autoload.php');

use OpenEMR\Gacl\GaclAdminApi;
use OpenEMR\Services\Storage\CacheDirectory;

$config_file ??= __DIR__ . '/../gacl.ini.php';

//Values supplied in $gacl_options array overwrite those in the config file.
if (file_exists($config_file)) {
    $config = parse_ini_file($config_file);

    if (is_array($config)) {
        $gacl_options = isset($gacl_options) ? array_merge($config, $gacl_options) : $config;
    }
    unset($config);
}

/** @var array<string, mixed>|null $gacl_options */
$gacl_api = new GaclAdminApi(is_array($gacl_options ?? null) ? $gacl_options : null);

$db = $gacl_api->db;

$smarty = new Smarty();
$smarty->setCompileCheck(true);
$smarty->setTemplateDir($gacl_options['smarty_template_dir'] ?? '');
$smarty->setCompileDir((new CacheDirectory())->for('openemr-smarty'));

/*
 * Email address used in setup.php, please do not change.
 */
$author_email = 'ipso@snappymail.ca';

/*
 * Don't need to show notices, some of them are pretty lame and people get overly worried when they see them.
 * Mean while I will try to fix most of these. ;) Please submit patches if you find any I may have missed.
 */
//commented out below to instead have php decide which errors to show.
//error_reporting (E_ALL ^ E_NOTICE);
