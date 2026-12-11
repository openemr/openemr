<?php

/**
 * new_search_popup.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Tyler Wrenn <tyler@tylerwrenn.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2010-2017 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2020 Tyler Wrenn <tyler@tylerwrenn.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\PaginationUtils;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
if (!empty($_POST)) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
}

if (!AclMain::aclCheckCore('patients', 'demo')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/demo: Patient Search", xl("Patient Search"));
}

// The form posts fstart, but the pager links pass it on the query string.
$request = CurrentRequest::get();
$fstartRequest = $request->request->has('fstart')
    ? $request->request->get('fstart')
    : $request->query->get('fstart');
$fstart = is_numeric($fstartRequest) ? (int) $fstartRequest : 0;

$searchcolor = empty(OEGlobalsBag::getInstance()->get('layout_search_color')) ? 'var(--yellow)' : OEGlobalsBag::getInstance()->get('layout_search_color');
$simpleSearch = $_GET['simple_search'] ?? null;
?>
<!DOCTYPE html>
<html>
<head>
    <?php Header::setupHeader('opener'); ?>
<style>
  form {
    padding: 0;
    margin: 0;
  }

  #searchCriteria {
    text-align: center;
    width: 100%;
    font-size: 0.8rem;
    background-color: var(--gray300);
    font-weight: bold;
    padding: 3px;
  }

  #searchResultsHeader th {
    font-size: 0.7rem;
  }

  #searchResults {
    width: 100%;
    height: 80%;
    overflow: auto;
  }

  #searchResults table {
    width: 100%;
    border-collapse: collapse;
    background-color: var(--white);
  }

  #searchResults tr {
    cursor: pointer;
  }

  #searchResults td {
    font-size: 0.7rem;
    border-bottom: 1px solid var(--gray200);
  }

  .topResult {
    background-color: <?php echo attr($searchcolor); ?>;
  }

  .billing {
    color: var(--danger);
    font-weight: bold;
  }

  .highlight {
    background-color: var(--info);
    color: var(--white);
  }
</style>
</head>
<body class="body_top">
    <form method='post' action='new_search_popup.php' name='theform'>
        <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
        <input type='hidden' name='fstart' value='<?php echo attr((string) $fstart); ?>' />
        <?php
        $MAXSHOW = 100; // maximum number of results to display at once

        // Construct query and save search parameters as form fields.
        // An interesting requirement is to sort on the number of matching fields.

        $message = "";
        $numfields = 0;
        $relevance = "0";
        // array to hold the sql parameters for binding
        //  Note in this special situation, there are two:
        //   1. For the main sql statement - $sqlBindArray
        //   2. For the _set_patient_inc_count function - $sqlBindArraySpecial
        //      (this only holds $where and not $relevance binded values)
        $sqlBindArray = [];
        $sqlBindArraySpecial = [];
        $where = "1 = 0";

        // Whitelist valid column names from patient_data to prevent SQL injection
        // via user-controlled request parameter names.
        $pdColumns = sqlListFields('patient_data');

        foreach ($_REQUEST as $key => $value) {
            if (!str_starts_with((string) $key, 'mf_')) {
                continue; // "match field"
            }
            $fldname = substr((string) $key, 3);
            if (!in_array($fldname, $pdColumns)) {
                continue; // skip invalid column names
            }
            // pubpid requires special treatment.  Match on that is fatal.
            $quotedField = "`" . $fldname . "`";
            if ($fldname == 'pubpid') {
                $relevance .= " + 1000 * ( " . $quotedField . " LIKE ? )";
                array_push($sqlBindArray, $value);
            } else {
                $relevance .= " + ( " . $quotedField . " LIKE ? )";
                array_push($sqlBindArray, $value);
            }
            $where .= " OR " . $quotedField . " LIKE ?";
            array_push($sqlBindArraySpecial, $value);
            echo "<input type='hidden' name='" . attr($key) . "' value='" . attr($value) . "' />\n";
            ++$numfields;
        }

        $sql = "SELECT *, ( $relevance ) AS relevance, " .
            "DATE_FORMAT(DOB,'%m/%d/%Y') as DOB_TS " .
            "FROM patient_data WHERE $where " .
            "ORDER BY relevance DESC, lname, fname, mname " .
            "LIMIT ? OFFSET ?";

        $sqlBindArray = array_merge($sqlBindArray, $sqlBindArraySpecial);
        $sqlBindArray[] = $MAXSHOW;
        $sqlBindArray[] = $fstart;
        $rez = sqlStatement($sql, $sqlBindArray);
        $result = [];
        while ($row = sqlFetchArray($rez)) {
            $result[] = $row;
        }
        _set_patient_inc_count($MAXSHOW, count($result), $where, $sqlBindArraySpecial);
        ?>
    </form>
    <div class="table-responsive">
        <table class="table border-0" cellpadding='5' cellspacing='0'>
            <tr>
                <td class='text'>
                    &nbsp;
                </td>
                <td class='text text-center'>
                    <?php if ($message) {
                        echo "<span class='text-danger font-weight-bold'>" . text($message) . "</span>\n";
                    } ?>
                </td>
                <td class='text text-right'><?php
                    $paginator = new PaginationUtils();
                    echo $paginator->render(
                        offset: $fstart,
                        pageSize: $MAXSHOW,
                        totalCount: OEGlobalsBag::getInstance()->get('PATIENT_INC_COUNT'),
                        filename: basename(__FILE__),
                        separator: '&nbsp;'
                    );
                    ?></td>
            </tr>
        </table>
    </div>
    <div id="searchResultsHeader" class="table-responsive">
        <table class="table">
            <thead class="thead-light">
            <tr>
                <th class="srID" scope="col"><?php echo xlt('Hits'); ?></th>
                <th class="srName" scope="col"><?php echo xlt('Name'); ?></th>
                <?php
                // This gets address plus other fields that are mandatory, up to a limit of 5.
                $extracols = [];
                $tres = sqlStatement("SELECT field_id, title FROM layout_options " .
                    "WHERE form_id = 'DEM' AND field_id != '' AND " .
                    "( uor > 1 OR uor > 0 AND edit_options LIKE '%D%' ) AND " .
                    "field_id NOT LIKE 'title' AND " .
                    "field_id NOT LIKE '_name' " .
                    "ORDER BY group_id, seq, title LIMIT 9");
                while ($trow = sqlFetchArray($tres)) {
                    $extracols[$trow['field_id']] = $trow['title'];
                    echo "<th class='srMisc' scope='col'>" . text(xl_layout_label($trow['title'])) . "</th>\n";
                }
                ?>
            </tr>
            </thead>
            <tr id="searchResults">
                <?php
                $pubpid_matched = false;
                if ($result) {
                    foreach ($result as $iter) {
                        $relevance = $iter['relevance'];
                        if ($relevance > 999) {
                            $relevance -= 999;
                            $pubpid_matched = true;
                        }
                        echo "<tr id='" . attr($iter['pid']) . "' class='oneresult";
                        // Highlight entries where all fields matched.
                        echo $numfields <= $iter['relevance'] ? " topresult" : "";
                        echo "'>";
                        echo "<td class='srID'>" . text($relevance) . "</td>\n";
                        echo "<td class='srName'>" . text($iter['lname'] . ", " . $iter['fname']) . "</td>\n";
                        foreach ($extracols as $field_id => $title) {
                            echo "<td class='srMisc'>" . text($iter[$field_id]) . "</td>\n";
                        }
                    }
                }
                ?>
            </tr>
        </table>
        <div style="text-align: center;">
            <?php if ($pubpid_matched) { ?>
                <input class='btn btn-primary' type='button' value='<?php echo xla('Cancel'); ?>' onclick='dlgclose();' />
            <?php } else { ?>
                <button id='confirmCreate' class='btn btn-primary my-1' type='button' value='true' onclick='dlgclose("srcConfirmSave", false);'><?php echo xla('Confirm Create New Patient'); ?></button>
                <button class='btn btn-primary my-1' type='button' value='Cancel' onclick='dlgclose();'><?php echo xla('Cancel'); ?></button>
            <?php } ?>
        </div>
<script>
    // jQuery stuff to make the page a little easier to use
    $(function () {
        $(".oneresult").mouseover(function () {
            $(this).addClass("highlight");
        });
        $(".oneresult").mouseout(function () {
            $(this).removeClass("highlight");
        });
        <?php if (empty($simpleSearch)) { ?>
        $(".oneresult").click(function () {
            SelectPatient(this);
        });
        <?php } ?>
    });

    var SelectPatient = function (eObj) {
        <?php
        // The layout loads just the demographics frame here, which in turn
        // will set the pid and load all the other frames.
        $newPage = '../patient_file/summary/demographics.php';
        $target = "document";
        ?>
        objID = eObj.id;
        var parts = objID.split("~");
        const params = new URLSearchParams({
            set_pid: parts[0],
            csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>
        });
        opener.<?php echo $target; ?>.location.href = <?php echo js_escape($newPage); ?> + '?' + params;
        dlgclose();
        return true;
    }

    var f = opener.document.forms[0];
    <?php if ($pubpid_matched) { ?>
    alert(<?php echo xlj('A patient with this ID already exists.'); ?>);
    <?php } else { ?>
    // unclear if still needed.
    if (typeof f.create !== 'undefined') {
        f.create.value = <?php echo xlj('Confirm Create New Patient'); ?>;
    }
    <?php } ?>
    <?php if (count($result ?? []) === 0) { ?>
        <?php if ($numfields === 0) { ?>
    $("<td><h5><?php echo xlt('No match fields were provided for comparison.'); ?></h5></td>").appendTo("#searchResults");
        <?php } else { ?>
    $("<td><h5><?php echo xlt('No matches were found.'); ?></h5></td>").appendTo("#searchResults");
        <?php } ?>
    <?php } ?>
</script>
</body>
</html>
