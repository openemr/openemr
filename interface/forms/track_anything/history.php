<?php

/**
 * Encounter form to track any clinical parameter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Joe Slam <trackanything@produnis.de>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2014 Joe Slam <trackanything@produnis.de>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once(__DIR__ . "/../../globals.php");
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

// Tracks are clinical measurements: patients/med, plus the form's own permission
// since this page is also opened from the encounter form.
if (!AclMain::aclCheckCore('patients', 'med') || !AclMain::aclCheckForm('track_anything')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/med and the track_anything form: Track history", xl("Tracker"));
}

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$pid = PatientSessionUtil::getPid();
$web_root = OEGlobalsBag::getInstance()->getWebRoot();
$request = CurrentRequest::get();

$returnurl = 'encounter_top.php';
// A POST comes from the encounter form's report, a GET from the dashboard's Tracks card.
$formid = $request->request->getInt('formid');
$fromencounter = 1;
if ($formid <= 0) {
    $formid = $request->query->getInt('formid');
    $fromencounter = 0;
}

$postedFromEncounter = $request->request->getInt('fromencounter');
if ($postedFromEncounter !== 0) {
    $fromencounter = $postedFromEncounter;
}

// The track definition is read through the form id, so it must be the session patient's own track.
EncounterFormAccess::assertFormBelongsToSessionPatient($formid, 'track_anything', $pid);

// get $_POSTed vars
//----------------------
$ASC_DESC = InputString::of(CurrentRequest::get()->request, 'ASC_DESC');

if (!$ASC_DESC) {
    $ASC_DESC = "DESC"; # order DESC by default
}

// ---------- end $_POSTed vars


// set up some vars
//-------------------
$items_c        = 0;        # (count how many items are tracked)
$items_n        = [];  # (save items names)
$row_gl         = 0;        # (global count of data_rows)
$row_lc         = 0;        # (local count of data_rows)
$hidden_loop    = '';       # (collects all <input type='hidden'> entries )
$date_global    = [];  # (collects items datetime for global rows)
$value_global   = [];  # (collects items' values [global array])
$date_local     = [];  # (collects items' datetime for local row)
$value_local    = [];  # (collects item's values [local array])
$save_item_flag = 0;        # flag to get item_names
$localplot      = 0;        # flag if local plot-button is shown
$localplot_c    = [];  # dummy counter for localplot
$globalplot     = 0;        # flag if global plot-button is shown
$globalplot_c   = [];  # flag if global plot-button is shown
$track_count    = 0;        # counts tracks and generates div-ids
$row            = 0;        # cumulative data-row counter (used at $row++ inside loop)
// -----------end setup vars

$session = SessionWrapperFactory::getInstance()->getActiveSession();

echo "<html><head>";
// Javascript support and Javascript-functions
//******* **********************************
?>

<?php require OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/dygraphs.js.php'; ?>

<?php Header::setupHeader('dygraphs'); ?>

<title><?php echo xlt('Tracker')?></title>


<link rel="stylesheet" href="<?php echo attr('style.css?' . QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>">

<script>
//-------------- checkboxes checked checker --------------------
// Pass the checkbox name to the function
function getCheckedBoxes(chkboxName) {
  var checkboxes = document.getElementsByName(chkboxName);
  var checkedValue = [];
  // loop over them all
  for (var i=0; i<checkboxes.length; i++) {
     // And stick the checked ones onto an array...
     if (checkboxes[i].checked) {
        checkedValue.push(checkboxes[i].value);
     }
  }
  return checkedValue;
}
//---------------------------------------------------------------


// plot the current graph
//------------------------------------------------------
function plot_graph(checkedBoxes, theitems, thetrack, thedates, thevalues, trackCount){
    top.restoreSession();
    return $.ajax({ url: '<?php echo $web_root; ?>/library/ajax/graph_track_anything.php',
             type: 'POST',
             data: { dates:  thedates,
                     values: thevalues,
                     items:  theitems,
                     track:  thetrack,
                     thecheckboxes: checkedBoxes,
                     csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>
                   },
             dataType: "json",
             success: function(returnData){
                 g2 = new Dygraph(
                     document.getElementById("graph" + trackCount),
                     returnData.data_final,
                     {
                         title: returnData.title,
                         delimiter: '\t',
                         xRangePad: 20,
                         yRangePad: 20,
                         xlabel: xlabel_translate
                     }
                 );
            },
            error: function (XMLHttpRequest, textStatus, errorThrown) {
                alert(XMLHttpRequest.responseText);
                //alert("XMLHttpRequest="+XMLHttpRequest.responseText+"\ntextStatus="+textStatus+"\nerrorThrown="+errorThrown);
            }

    }); // end ajax query
}
//------------------------------------------------------
</script>
<?php

//#########################################################
// Here starts webpage-output
//-------------------------------

echo "</head><body class='body_top'>";

echo "<div id='track_anything'>";
// Choose output mode (order ASC vs order DESC)
//---------------------------------------------
echo "<form method='post' action='history.php' onsubmit='return top.restoreSession()'>";
echo "<table><tr>";
echo "<td class='menu'><input type='radio' name='ASC_DESC' ";
if ($ASC_DESC === 'ASC') {
    echo "checked='checked' ";
}

echo " value='ASC'> " . xlt('ASC') . " &nbsp;";
echo "<input type='radio' name='ASC_DESC' ";
if ($ASC_DESC !== 'ASC') {
    echo "checked='checked' ";
}

echo " value='DESC'> " . xlt('DESC');
echo "</td>";
echo "<td class='menu'><input class='graph_button' type='submit' name='submit' value='" . xla('Order Tracks') . "' /></td>";
echo "<input type='hidden' name='formid' value='" . attr((string) $formid) . "'>";
echo "<input type='hidden' name='fromencounter' value='" . attr((string) $fromencounter) . "'>";
// --------/end Choose output ASC/DESC

// go to encounter or go to demographics
//---------------------------------------------
if ($fromencounter === 1) {
    echo "<td>&nbsp;&nbsp;&nbsp;<a class='btn btn-primary' href='" . OEGlobalsBag::getInstance()->getWebRoot() . "/interface/patient_file/encounter/$returnurl' onclick='top.restoreSession()'><span>" . xlt('Back to encounter') . "</span></a></td>";
}

if ($fromencounter == 0) {
    echo "<td>&nbsp;&nbsp;&nbsp;<a href='../../patient_file/summary/demographics.php' ";
    echo " class='btn btn-primary' onclick='top.restoreSession()'>";
    echo "<span>" . xlt('Back to Patient') . "</span></a></td>";
}

//---------------------------------------------

echo "</tr></table>";
echo "</form>";
echo "<hr>";


// get name and id of selected track
$spell  = "SELECT form_track_anything.procedure_type_id AS the_id, form_track_anything_type.name AS the_name ";
$spell .= "FROM form_track_anything ";
$spell .= "INNER JOIN form_track_anything_type ON form_track_anything.procedure_type_id = form_track_anything_type.track_anything_type_id ";
$spell .= "WHERE id = ? AND form_track_anything_type.active = 1";
//---
$myrow = sqlQuery($spell, [$formid]);
    $the_procedure = $myrow["the_id"];
    $the_procedure_name = $myrow["the_name"];


// print out track report
//###########################
echo "<h3>" . xlt('Track Report') . "</h3>";
echo "<table id='track_anything' border=0>";
echo "<tr><td> " . xlt('Track') . ": </td><td>" . text($the_procedure_name) . "</td></tr>";
echo "</table>";
echo "<hr>";




// get all track data, sort it by date $ASC_DESC, print it out grouped by encounter
$spell  = "SELECT form_track_anything.id, forms.encounter, form_track_anything_results.track_timestamp AS sortdate ";
$spell .= "FROM form_track_anything ";
$spell .= "JOIN forms ON form_track_anything.id = forms.form_id ";
$spell .= "JOIN form_track_anything_results ON form_track_anything.id = form_track_anything_results.track_anything_id ";
$spell .= "WHERE form_track_anything.procedure_type_id = ?  ";
$spell .= "AND forms.formdir = 'track_anything' AND forms.pid = ? ";
$spell .= "GROUP BY id ";
$spell .= "ORDER BY sortdate " . escape_sort_order($ASC_DESC);
//---
$query = sqlStatement($spell, [$the_procedure,$pid]);
while ($myrow = sqlFetchArray($query)) {
    $the_track = $myrow["id"];
    $the_encounter = $myrow["encounter"];
    $track_count++;

    // reset local arrays;
    $date_local     = [];  # (collects items' datetime for local row)
    $value_local    = [];  # (collects item's values [local array])
    $localplot_c    = []; // counter to decide if graph-button is shown
    $shownameflag   = 0; // show table-head ?
    $localplot      = 0; // show graph-button?
    $col            = 0; // how many Items per row
    $row_lc         = 0; // local row counter
    // --- end reset local arrays


    // get every single tracks
    echo "<div id='graph" . attr($track_count) . "' class='chart-dygraphs'> </div><br />"; // here goes the graph
    echo "<small>[" . xlt('Data from') . " ";
    $encounterQuery = http_build_query(['set_encounter' => $the_encounter, 'csrf_token_form' => CsrfUtils::collectCsrfToken(session: $session)]);
    echo "<a href='../../patient_file/encounter/encounter_top.php?" . attr($encounterQuery) . "' target='RBot'>" . xlt('encounter') . " #" . text($the_encounter) . "</a>]";
    echo "</small>";
    echo "<table border='1'>";
    $spell2  = "SELECT DISTINCT track_timestamp ";
    $spell2 .= "FROM form_track_anything_results ";
    $spell2 .= "WHERE track_anything_id = ? ";
    $spell2 .= "ORDER BY track_timestamp " . escape_sort_order($ASC_DESC);
    $query2 = sqlStatement($spell2, [$the_track]);
    while ($myrow2 = sqlFetchArray($query2)) {
        $thistime = $myrow2['track_timestamp'];
        $shownameflag++;

        // get data of this specific track
        $spell3  = "SELECT form_track_anything_results.itemid, form_track_anything_results.result, form_track_anything_type.name AS the_name ";
        $spell3 .= "FROM form_track_anything_results ";
        $spell3 .= "INNER JOIN form_track_anything_type ON form_track_anything_results.itemid = form_track_anything_type.track_anything_type_id ";
        $spell3 .= "WHERE track_anything_id = ? AND track_timestamp = ? AND form_track_anything_type.active = 1 ";
        $spell3 .= "ORDER BY form_track_anything_results.track_timestamp " . escape_sort_order($ASC_DESC) . ", ";
        $spell3 .= " form_track_anything_type.position ASC, the_name ASC ";
        $query3  = sqlStatement($spell3, [$the_track, $thistime]);

        // print local <table>-heads
        // ----------------------------
        if ($shownameflag === 1) {
            echo "<tr><th class='time'>" . xlt('Time') . "</th>";
            while ($myrow3 = sqlFetchArray($query3)) {
                echo "<th class='item'>&nbsp;" . text($myrow3['the_name']) . "&nbsp;</th>"; //

                if ($save_item_flag == 0) {
                    $items_n[$items_c] = $myrow3['the_name']; // save item names
                    $items_c++; // count number of items
                }

                $col++;
            }

            $save_item_flag++;
            echo "</tr>";
        }

        // -----/end print local table head

        // data-rows
        echo "<tr><td class='time'>&nbsp;" . text($thistime) . "</td>";
        $col_i = 0; // how many columns
        $date_global[$row_gl] = $thistime; // save datetime into global array
        $date_local[$row_lc]  = $thistime; // save datetime into local array

        $query3  = sqlStatement($spell3, [$the_track, $thistime]);
        while ($myrow3 = sqlFetchArray($query3)) {
            echo "<td class='item'>&nbsp;" . text($myrow3['result']) . "&nbsp;</td>";
            if (is_numeric($myrow3['result'])) {
                    $value_global[$col_i][$row_gl] = $myrow3['result']; // save value into global array
                    $value_local[$col_i][$row_lc]  = $myrow3['result']; // save value into local array
            }

            $col_i++;
        }

        echo "</tr>";
        $row++;
        $row_gl++;
        $row_lc++;
    }

    // check for each column if there is any numeric data
    // and show checkbox if so...
    //----------------------------------------------------
    echo "<tr>";
    echo "<td class='check'>" . xlt('Check items to graph') . " </td>"; //
    for ($col_i = 0; $col_i < $col; $col_i++) {
        echo "<td class='check'>";
        for ($row_b = 0; $row_b < $row_lc; $row_b++) {
            if (is_numeric($value_local[$col_i][$row_b])) {
                if (empty($localplot_c[$col_i])) {
                    $localplot_c[$col_i] = 1;
                } else {
                    $localplot_c[$col_i]++; // count more than 1 to show graph-button
                }

                if (empty($globalplot_c[$col_i])) {
                    $globalplot_c[$col_i] = 1;
                } else {
                    $globalplot_c[$col_i]++;
                }
            }
        }

        // show graph-checkbox only if we have more than 1 valid data
        if ($localplot_c[$col_i] > 1 || $globalplot_c[$col_i] > 1) {
            echo "<input type='checkbox' name='check_col" . attr($track_count) . "' value='" . attr($col_i) . "'>";
            if ($localplot_c[$col_i] > 1) {
                $localplot++;
            }

            $globalplot++;
        }

        echo "</td>";
    }


    echo "</tr>";
    echo "</tr></table>";
    echo "<table>";
    echo "<tr>";
    echo "<td class='check'>" . xlt('With checked items plot') . ":</td>"; //
    echo "<td class='check'>";
    if ($localplot > 0) {
        echo "<input type='button' class='graph_button'  onclick='get_my_graph" . attr($track_count) . "(\"local\")' name='' value='" . xla('encounter data') . "'>";
    }

    if ($localplot > 0 && $globalplot > 0) {
            echo "<br />";
    }

    if ($globalplot > 0) {
        echo "<input type='button' class='graph_button'  onclick='get_my_graph" . attr($track_count) . "(\"global\")' name='' value='" . xla('data of all encounters so far') . "'>";
    }

    echo "</td>";
    echo "</tr>";
    echo "</table>";
    echo "<br /><hr>";
// ~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~
// onClick create graph javascript method
// ~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~
// ~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~
    ?>
<script>
function get_my_graph<?php echo attr($track_count); ?>(where){
    top.restoreSession();
    if(where=="local"){
        //alert("local");
        var thedates = JSON.stringify(<?php echo json_encode($date_local); ?>);
        var thevalues =  JSON.stringify(<?php echo json_encode($value_local); ?>);
    }
    if(where=="global"){
        //alert("global");
        var thedates = JSON.stringify(<?php echo json_encode($date_global); ?>);
        var thevalues =  JSON.stringify(<?php echo json_encode($value_global); ?>);
    }

    var checkedBoxes = JSON.stringify(getCheckedBoxes("check_col<?php echo attr($track_count) ?>"));
    var theitems = JSON.stringify(<?php echo json_encode($items_n); ?>);
    var thetrack = JSON.stringify(<?php echo json_encode($the_procedure_name); ?>);
    plot_graph(checkedBoxes, theitems, thetrack, thedates, thevalues, <?php echo attr($track_count); ?>);
}
</script>
    <?php
// ~~~~~~~~~~~~~~~~~ / end javascript method ~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~
// ~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~
} // end while get all trackdata


//#########################################################
// This is the End
echo "<p>" . xlt('End of report') . ".</p>";

echo "<hr>";

// Choose output mode (order ASC vs order DESC)
//---------------------------------------------
echo "<form method='post' action='history.php' onsubmit='return top.restoreSession()'>";
echo "<table><tr>";
echo "<td class='menu'><input type='radio' name='ASC_DESC' ";
if ($ASC_DESC === 'ASC') {
    echo "checked='checked' ";
}

echo " value='ASC'> " . xlt('ASC') . " &nbsp;";
echo "<input type='radio' name='ASC_DESC' ";
if ($ASC_DESC !== 'ASC') {
    echo "checked='checked' ";
}

echo " value='DESC'> " . xlt('DESC');
echo "</td>";
echo "<td class='menu'><input class='graph_button' type='submit' name='submit' value='" . xlt('Order Tracks') . "' /></td>";
echo "<input type='hidden' name='formid' value='" . attr((string) $formid) . "'>";
echo "<input type='hidden' name='fromencounter' value='" . attr((string) $fromencounter) . "'>";
// --------/end Choose output ASC/DESC


// go to encounter or go to demographics
//---------------------------------------------
if ($fromencounter === 1) {
    echo "<td>&nbsp;&nbsp;&nbsp;<a class='btn btn-primary' href='" . OEGlobalsBag::getInstance()->getWebRoot() . "/interface/patient_file/encounter/$returnurl' onclick='top.restoreSession()'><span>" . xlt('Back to encounter') . "</span></a></td>";
}

if ($fromencounter == 0) {
    echo "<td>&nbsp;&nbsp;&nbsp;<a href='../../patient_file/summary/demographics.php' ";
    echo " class='btn btn-primary' onclick='top.restoreSession()'>";
    echo "<span>" . xlt('Back to Patient') . "</span></a></td>";
}

//---------------------------------------------
echo "</tr></table>";
echo "</form>";
echo "</div>";
// ------------ that's it, bye
formFooter();
?>
