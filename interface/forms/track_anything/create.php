<?php

/**
 * Encounter form to track any clinical parameter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Joe Slam <trackanything@produnis.de>
 * @copyright Copyright (c) 2014 Joe Slam <trackanything@produnis.de>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$rootdir = OEGlobalsBag::getInstance()->getString('rootdir');
$web_root = OEGlobalsBag::getInstance()->getWebRoot();
$pid = PatientSessionUtil::getPid();
$encounter = EncounterSessionUtil::getEncounter();

// **** DB ACTION ******
$dbaction = trim(InputString::of(CurrentRequest::get()->request, 'dbaction') ?? '');

// Track Anything definitions are site-wide: every mutation (add / edit / delete /
// activate / deactivate) requires admin/super. The delete branch below already
// gates on this ACO; the add / edit / activate / deactivate branches share the
// same scope and need the same gate here so the admin boundary is uniform.
// Runs before any HTML output so AccessDeniedHelper::deny() can emit its 403.
if (($dbaction === 'add' || $dbaction === 'edit') && !AclMain::aclCheckCore('admin', 'super')) {
    AccessDeniedHelper::deny('Unauthorized Track Anything definition mutation');
}

formHeader("Form: Track anything");


?>
<head>
    <?php Header::setupHeader('track-anything'); ?>
<?php
echo "<div id='ta_type'>";

// save new item to a track
//-----------------------------
if ($dbaction === 'add') {
        $the_name   = InputString::of(CurrentRequest::get()->request, 'name');
        $the_descr  = InputString::of(CurrentRequest::get()->request, 'description');
        $the_pos    = InputString::of(CurrentRequest::get()->request, 'position');
        $the_parent = InputString::of(CurrentRequest::get()->request, 'parentid');
        $the_type   = InputString::of(CurrentRequest::get()->request, 'the_type');

    if ($the_name != null) {
        $insertspell  = "INSERT INTO form_track_anything_type ";
        $insertspell .= "(name, description, position, parent, active) VALUES (?,?,?,?,?)";
        $save_into_db = sqlInsert($insertspell, [$the_name, $the_descr, $the_pos, $the_parent,1]);
    } else {
        if ($the_type == 'add') {
            echo "<br /><span class='failure'>\n";
            echo xlt('Adding item to track failed') . ". ";
            echo xlt("Please enter at least the item's name") . ".";
            echo "</span><br /><br />\n";
        }

        if ($the_type == 'create') {
            echo "<br /><span class='failure'>\n";
            echo xlt('Creating new track failed') . ". ";
            echo xlt("Please enter at least the track's name") . ".";
            echo "</span><br /><br />\n";
        }
    }
}

// end save new item to track -----------------------------


// edit existing track/items
//-----------------------------
if ($dbaction === 'edit') {
        $the_name   = InputString::of(CurrentRequest::get()->request, 'name');
        $the_descr  = InputString::of(CurrentRequest::get()->request, 'description');
        $the_pos    = InputString::of(CurrentRequest::get()->request, 'position');
        $the_item = InputString::of(CurrentRequest::get()->request, 'itemid');

    if ($the_name != null) {
        $updatespell  = "UPDATE form_track_anything_type ";
        $updatespell .= "SET name = ?, description = ?, position = ? ";
        $updatespell .= "WHERE track_anything_type_id = ? ";
        sqlStatement($updatespell, [$the_name, $the_descr, $the_pos, $the_item]);
    } else {
        echo "<br /><span class='failure'>\n";
        echo xlt('Editing failed') . ". ";
        echo xlt("Field 'name' cannot be NULL") . ".";
        echo "</span><br /><br />\n";
    }
}

// end edit -----------------------------

//-----------------------------
if ($dbaction === 'delete' && AclMain::aclCheckCore('admin', 'super')) {
        $the_item   = InputString::of(CurrentRequest::get()->request, 'itemid');
        $deletespell  = "DELETE FROM form_track_anything_type ";
        $deletespell .= "WHERE track_anything_type_id = ? ";
        sqlStatement($deletespell, [$the_item]);
}

// end edit -----------------------------

// *** END DB ACTIONS


// Create a new track
$create_track = trim(InputString::of(CurrentRequest::get()->request, 'create_track') ?? '');
if ($create_track) {
    echo "<table class='create'><tr><td>\n";
    echo "<b>" . xlt('Create a new track')  . " </b><br />&nbsp;";
    echo "<form method='post' action='" . $rootdir . "/forms/track_anything/create.php' onsubmit='return top.restoreSession()'>\n";
    echo "<table>\n";
    echo "<tr>\n";
    echo "<th class='add'>" . xlt('Name') . "</th>\n";
    echo "<td class='add'><input type='text' size='12' name='name'></td>\n";
    echo "</tr><tr>\n";
    echo "<th class='add'>" . xlt('Description') . "</th>\n";
    echo "<td class='add'><input type='text' size='12' name='description'></td>\n";
    echo "</tr><tr>\n";
    echo "<th class='edit'>" . xlt('Position') . "</th>\n";
    echo "<td class='edit'><input type='text' size='12' name='position'></td>\n";
    echo "</tr>\n";
    echo "</table>\n";
    echo "<input type='hidden' name='parentid' value='0'>\n";
    echo "<input type='hidden' name='the_type' value='create'>\n";
    echo "<input type='hidden' name='dbaction' value='add'>\n";
    echo "<input type='submit' name='addsave' value='" . xla('Save') . "'>\n";
    echo "<input type='button' name='stop' value='" . xla('Back') . "' ";
    ?> onclick="top.restoreSession();location='<?php echo $web_root ?>/interface/forms/track_anything/create.php'"<?php
    echo " />\n";
    echo "</form>\n";
    echo "</td></tr></table>\n";
} // end create new track

// user clicked some buttons...
$the_item = trim(InputString::of(CurrentRequest::get()->request, 'typeid') ?? '');
if ($the_item) {
    $add        = InputString::of(CurrentRequest::get()->request, 'add');
    $edit       = InputString::of(CurrentRequest::get()->request, 'edit');
    $delete     = InputString::of(CurrentRequest::get()->request, 'delete');
    $deactivate = InputString::of(CurrentRequest::get()->request, 'deact');
    $activate   = InputString::of(CurrentRequest::get()->request, 'act');

    // add a new item to track
    //------------------------
    if ($add) {
        // add item to parent
        echo "<table class='add'><tr><td>";
        $spell  = "SELECT name FROM form_track_anything_type ";
        $spell .= "WHERE track_anything_type_id = ?";
        $myrow = sqlQuery($spell, [$the_item]);
        echo "<br />&nbsp;&nbsp;";
        echo xlt('Add item to track')  . " <b>" . text($myrow['name']) . "</b><br />&nbsp;\n";
        echo "<form method='post' action='" . $rootdir . "/forms/track_anything/create.php' onsubmit='return top.restoreSession()'>\n";
        echo "<table>\n";
        echo "<tr>\n";
        echo "<th class='add'>" . xlt('Name') . "</th>\n";
        echo "<td class='add'><input type='text' size='12' name='name'></td>\n";
        echo "</tr><tr>\n";
        echo "<th class='add'>" . xlt('Description') . "</th>\n";
        echo "<td class='add'><input type='text' size='12' name='description'></td>\n";
        echo "</tr><tr>\n";
        echo "<th class='edit'>" . xlt('Position') . "</th>\n";
        echo "<td class='edit'><input type='text' size='12' name='position'></td>\n";

        echo "</tr>\n";
        echo "</table>\n";
        echo "<input type='hidden' name='parentid' value='" . attr($the_item) . "'>\n";
        echo "<input type='hidden' name='dbaction' value='add'>\n";
        echo "<input type='hidden' name='the_type' value='add'>\n";
        echo "<input type='submit' name='addsave' value='" . xla('Save') . "'>\n";
        echo "<input type='button' name='stop' value='" . xla('Back') . "' ";
        ?> onclick="top.restoreSession();location='<?php echo $web_root ?>/interface/forms/track_anything/create.php'"<?php
        echo " />\n";
        echo "</form>\n";
        echo "</td></tr></table>\n";
    }// end add item------------------


    if ($edit) {
        echo "<table class='edit'><tr><td>";
        $spell  = "SELECT name, description, position FROM form_track_anything_type ";
        $spell .= "WHERE track_anything_type_id = ?";
        $myrow = sqlQuery($spell, [$the_item]);
        $the_name   = $myrow['name'];
        $the_descr  = $myrow['description'];
        $the_pos    = $myrow['position'];
        echo "<br />&nbsp;&nbsp;";
        echo xlt('Edit')  . " <b>" . text($the_name) . "</b><br />&nbsp;";
        echo "<form method='post' action='" . $rootdir . "/forms/track_anything/create.php' onsubmit='return top.restoreSession()'>\n";
        echo "<table>\n";
        echo "<tr>\n";
        echo "<th class='edit'>" . xlt('Name') . "</th>\n";
        echo "<td class='edit'><input type='text' size='12' name='name' value='" . attr($the_name) . "'></td>\n";
        echo "</tr><tr>\n";
        echo "<th class='edit'>" . xlt('Description') . "</th>\n";
        echo "<td class='edit'><input type='text' size='12' name='description' value='" . attr($the_descr) . "'></td>\n";
        echo "</tr><tr>\n";
        echo "<th class='edit'>" . xlt('Position') . "</th>\n";
        echo "<td class='edit'><input type='text' size='12' name='position' value='" . attr($the_pos) . "'></td>\n";
        echo "</tr>\n";
        echo "</table>\n";
        echo "<input type='hidden' name='itemid' value='" . attr($the_item) . "'>\n";
        echo "<input type='hidden' name='dbaction' value='edit'>\n";
        echo "<input type='submit' name='addsave' value='" . xla('Save') . "'>\n";
        echo "<input type='button' name='stop' value='" . xla('Back') . "' ";
        ?> onclick="top.restoreSession();location='<?php echo $web_root ?>/interface/forms/track_anything/create.php'"<?php
        echo " />\n";
        echo "</form>\n";
        echo "</td></tr></table>\n";
    }

    if ($delete) {
        echo "<table class='del'><tr><td>\n";
        $spell  = "SELECT name FROM form_track_anything_type ";
        $spell .= "WHERE track_anything_type_id = ?";
        $myrow = sqlQuery($spell, [$the_item]);
        $the_name   = $myrow['name'];

        echo "<br />&nbsp;&nbsp;<span class='failure'>\n";
        echo xlt('Are you sure you want to delete') . " <b>" . text($the_name) . "</b>?</span><br />\n";
        echo "<form method='post' action='" . $rootdir . "/forms/track_anything/create.php' onsubmit='return top.restoreSession()'>\n";
        echo "<input type='hidden' name='itemid' value='" . attr($the_item) . "'>\n";
        echo "<input type='hidden' name='dbaction' value='delete'>\n";
        echo "&nbsp;&nbsp;<input type='submit' class='delete_button' name='addsave' value='" . xla('Delete') . "'>\n";
        echo "&nbsp;&nbsp;<input type='button' class='nodelete_button' name='stop' value='" . xla('Back') . "' ";
        ?> onclick="top.restoreSession();location='<?php echo $web_root ?>/interface/forms/track_anything/create.php'"<?php
        echo " />\n";
        echo "</form><br /><br />\n";
        echo "</td></tr></table>\n";
    }


    if (($deactivate || $activate) && !AclMain::aclCheckCore('admin', 'super')) {
        http_response_code(403);
        echo xlt('Not Authorized');
        exit;
    }

    if ($deactivate) {
    // deactivate the item/track
        $updatespell  = "UPDATE form_track_anything_type ";
        $updatespell .= "SET active = '0' ";
        $updatespell .= "WHERE track_anything_type_id = ? ";
        sqlStatement($updatespell, [$the_item]);
    }

    if ($activate) {
    // activate the item/track
        $updatespell  = "UPDATE form_track_anything_type ";
        $updatespell .= "SET active = '1' ";
        $updatespell .= "WHERE track_anything_type_id = ? ";
        sqlStatement($updatespell, [$the_item]);
    }
} // end user clicked button



// ================================================================0
// Here comes the page...

echo "<br />&nbsp;&nbsp;<b>\n";
echo xlt('Create and modify tracks');
echo "</b><br /><br />\n";
echo "<table width='100%'>\n";
 echo "<tr>\n";
  echo "<th width='30%'>" . xlt('Name') . "</th>\n";
  echo "<th width='45%'>" . xlt('Description') . "</th>\n";
  echo "<th width='5%'>" . xlt('Pos{{Abbreviation for Position}}') . ".</th>\n";
  echo "<th width='20%'>&nbsp; </th>\n";
 echo "</tr>\n";
// get all track-setups
$spell  = "SELECT * FROM form_track_anything_type ";
$spell .= "WHERE parent = 0 ";
$spell .= "ORDER BY position ASC, active DESC, name ASC";
$result = sqlStatement($spell);
while ($myrow = sqlFetchArray($result)) {
    $type_id        = $myrow['track_anything_type_id'];
    $type_name      = $myrow['name'];
    $type_pos       = $myrow['position'];
    $type_descr     = $myrow['description'];
    $type_active    = $myrow['active'];
    echo "<form method='post' action='" . $rootdir . "/forms/track_anything/create.php' onsubmit='return top.restoreSession()'>\n";

    echo "<tr>\n";
    if ($type_active == '1') {
        echo "<td class='parent'>&nbsp;&nbsp;" . text($type_name) . "</td>\n";
        echo "<td class='parent'>&nbsp;&nbsp;" . text($type_descr) . "</td>\n";
        echo "<td class='parent'>&nbsp;&nbsp;" . text($type_pos) . "</td>\n";
    } elseif ($type_active == '0') {
        echo "<td class='deactivate'>&nbsp;&nbsp;" . text($type_name) . "</td>\n";
        echo "<td class='deactivate'>&nbsp;&nbsp;" . text($type_descr) . "</td>\n";
        echo "<td class='deactivate'>&nbsp;&nbsp;" . text($type_pos) . "</td>\n";
    }

    echo "<td class='op'>";
    echo "<input type='submit' class='ta_button' name='add' value='" . xla('Add') . "'>\n";
    echo "<input type='submit' class='ta_button' name='edit' value='" . xla('Edit') . "'>\n";
    if ($type_active == '1') {
        echo "<input type='submit' class='ta_button' name='deact' value='" . xla('Disable') . "'>\n";
    } elseif ($type_active == '0') {
        echo "<input type='submit' class='ta_button' name='act' value='" . xla('Enable') . "'>\n";
    }

    if (AclMain::aclCheckCore('admin', 'super')) {
        echo "<input type='submit' class='delete_button' name='delete' value='" . xla('Delete') . "'>\n";
    }

    echo "<input type='hidden' name='typeid' value='" . attr($type_id) . "'>";
    echo "</td></tr>\n";
    echo "</form>\n";
    $spell2  = "SELECT * FROM form_track_anything_type ";
    $spell2 .= "WHERE parent = ? ";
    $spell2 .= "ORDER BY position ASC, active DESC, name ASC";
    $result2 = sqlStatement($spell2, [$type_id]);
    while ($myrow2 = sqlFetchArray($result2)) {
        $item_id        = $myrow2['track_anything_type_id'];
        $item_name      = $myrow2['name'];
        $item_pos       = $myrow2['position'];
        $item_descr     = $myrow2['description'];
        $item_active    = $myrow2['active'];
        echo "<form method='post' action='" . $rootdir . "/forms/track_anything/create.php' onsubmit='return top.restoreSession()'>\n";
        echo "<tr>\n";
        if ($item_active == '1') {
            echo "<td class='child'>&nbsp;&nbsp;&nbsp;&nbsp; | " . text($item_name) . "</td>\n";
            echo "<td class='child'>&nbsp;&nbsp;&nbsp;&nbsp; | " . text($item_descr) . "</td>\n";
            echo "<td class='child'>&nbsp;&nbsp;&nbsp;&nbsp; | " . text($item_pos) . "</td>\n";
        } elseif ($item_active == '0') {
            echo "<td class='deactivate'>&nbsp;&nbsp;&nbsp;&nbsp; | " . text($item_name) . "</td>\n";
            echo "<td class='deactivate'>&nbsp;&nbsp;&nbsp;&nbsp; | " . text($item_descr) . "</td>\n";
            echo "<td class='deactivate'>&nbsp;&nbsp;&nbsp;&nbsp; | " . text($item_pos) . "</td>\n";
        }

        echo "<td class='op'>";
        echo "<input type='submit' class='ta_button' name='edit' value='" . xla('Edit') . "'>\n";
        if ($item_active == '1') {
            echo "<input type='submit' class='ta_button' name='deact' value='" . xla('Disable') . "'>\n";
        } elseif ($item_active == '0') {
            echo "<input type='submit' class='ta_button' name='act' value='" . xla('Enable') . "'>\n";
        }

        if (AclMain::aclCheckCore('admin', 'super')) {
            echo "<input type='submit' class='delete_button' name='delete' value='" . xla('Delete') . "'>\n";
        }

        echo "<input type='hidden' name='typeid' value='" . attr($item_id) . "'>\n";
        echo "</td></tr>\n";
        echo "</form>\n";
    } // end while $myrow2
    echo "</tr>\n";
} // end while $myrow
echo "</table>\n";

echo "<p align='center'>\n";
echo "<form method='post' action='" . $rootdir . "/forms/track_anything/create.php' onsubmit='return top.restoreSession()'>\n";
echo "<input type='submit' name='create_track' value='" . xla('Create new Track') . "' >\n";
echo "<input type='button' name='stop' value='" . xla('Back') . "' ";
// if in an encounter, go back to "select track"
if ($encounter) {
    ?> onclick="top.restoreSession();location='<?php echo $web_root ?>/interface/forms/track_anything/new.php'"<?php
// if not in an encounter, go back to "demographics"
} elseif (!$encounter && $pid) {
    ?> onclick="top.restoreSession();location='<?php echo $web_root ?>/interface/patient_file/summary/demographics.php'"<?php
} elseif (!$encounter && !$pid) {
    ?> onclick="top.restoreSession();location='<?php echo $web_root ?>/interface/new/new.php'"<?php
}

echo " />\n";
echo "</p>\n";
echo "</form>\n";
echo "</div>\n";
?>
