<?php

/**
 * Script to pick a procedure order type from the compendium.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2013 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

// The picker's state travels in the URL; the search form posts its fields
$request = CurrentRequest::get();
$getParams = $request->query;
$postParams = $request->request;

// Callers send '' or 'null' when no lab is chosen. lab_id 0 means "use the
// parent's lab", so anything but a positive ID means no lab, never lab 0.
$labIdInput = $getParams->getString('labid');
$labid = ctype_digit($labIdInput) && (int) $labIdInput > 0 ? (int) $labIdInput : null;
$addFavorite = $getParams->has('addfav');
$hasFormId = $getParams->has('formid');
$formId = $getParams->getInt('formid');
$formSeq = $getParams->getInt('formseq');

// The picker reloads itself, by search or by selection, with the state it opened with
$pickerParams = [];
if ($labid !== null) {
    $pickerParams['labid'] = $labid;
}
if ($addFavorite) {
    $pickerParams['addfav'] = $getParams->getString('addfav');
}
if ($hasFormId) {
    $pickerParams['formid'] = $formId;
}
if ($getParams->has('formseq')) {
    $pickerParams['formseq'] = $formSeq;
}
$pickerUrl = 'find_order_popup.php?' . http_build_query($pickerParams);

//////////////////////////////////////////////////////////////////////
// The form was submitted with the selected code type.
if ($getParams->has('typeid')) {
    $grporders = [];
    $typeid = $getParams->getInt('typeid');
    $name = '';
    $ptrow = [];
    $codes = '';
    $transport = '';
    $testid = '';
    $proctype_name = '';
    if ($typeid) {
        $ptrow = sqlQuery("SELECT * FROM procedure_type WHERE procedure_type_id = ?", [$typeid]);
        $name = $ptrow['name'];
        $proctype = trim((string) $ptrow['procedure_type']);
        $codes = ($proctype === 'pro') ? '' : $ptrow['related_code'];
        $transport = trim($ptrow['transport'] ?? '');
        $testid = trim((string) $ptrow['procedure_code']);
        $proctype_name = trim((string) $ptrow['procedure_type_name']);

        if ($ptrow['procedure_type'] == 'fgp') {
            $res = sqlStatement("SELECT * FROM procedure_type WHERE parent = ? && procedure_type = 'for' ORDER BY seq, name, procedure_type_id", [$typeid]);
            while ($row = sqlFetchArray($res)) {
                $grporders[] = $row;
            }
        }
    }
    ?>
    <script src="<?php echo attr(OEGlobalsBag::getInstance()->getWebRoot() . '/interface/main/tabs/js/include_opener.js?' . QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>"></script>
    <script>
        if (opener.closed) {
            alert(<?php echo xlj('The destination form was closed; I cannot act on your selection.'); ?>);
        }
        else {
            <?php
            if ($addFavorite) {
                // Erase reloads with typeid 0, which leaves no order to copy
                // into the favorite; close without touching the opener's form
                $setFavorite = $typeid ? 'opener.set_new_fav(' . json_encode($ptrow) . ");\n" : '';
                echo $setFavorite . "window.close();";
            }
            $i = 0;
            $t = 0;
            do {
                if (!isset($grporders[$i]['procedure_type_id'])) {
                    echo "opener.set_proc_type(" . js_escape($typeid) . ", " . js_escape($name) . ", " . js_escape($codes) . ", " . js_escape($transport) . ", " . js_escape($proctype_name) . ", " . js_escape($testid) . ", '0');\n";
                } else {
                    $t = count($grporders) - $i;
                    $typeid = $grporders[$i]['procedure_type_id'] + 0;
                    $name = ($grporders[$i]['name']);
                    $codes = ($grporders[$i]['related_code']);
                    $transport = trim((string) $ptrow['transport']);
                    $testid = trim((string) $ptrow['procedure_code']);
                    $proctype_name = trim((string) $ptrow['procedure_type_name']);
                    echo "opener.set_proc_type(" . js_escape($typeid) . ", " . js_escape($name) . ", " . js_escape($codes) . ", " . js_escape($transport) . ", " . js_escape($proctype_name) . ", " . js_escape($testid) . ", " . js_escape($t) . ");\n";
                }
                // This is to generate the "Questions at Order Entry" for the Procedure Order form.
                // GET parms needed for this are: formid, formseq.
                if ($hasFormId) {
                    if ($typeid) {
                        require_once("qoe.inc.php");
                        $qoeHtml = generate_qoe_html($typeid, $formId, 0, $formSeq);
                        echo ' opener.set_proc_html(' . js_escape($qoeHtml) . ', "");' . "\n";
                    } else {
                        echo ' opener.set_proc_html("", "");' . "\n";
                    }
                }
                $i++;
            } while ($grporders[$i]['procedure_type_id'] ?? null);
            ?>
        }
        window.close();
    </script>
    <?php
    exit();
}

// End Submission.
//////////////////////////////////////////////////////////////////////

?>
<!DOCTYPE html>
<html>
<head>
    <?php Header::setupHeader(['opener']); ?>
    <title><?php echo xlt('Procedure Picker'); ?></title>

    <script>
        // Reload with the search form's state and the selected procedure type ID.
        function selcode(typeid) {
            const url = new URL(document.forms.theform.action);
            url.searchParams.set('typeid', typeid);
            location.href = url.href;
            return false;
        }
    </script>
</head>
<body>
<div class="container">
    <div class="row">
        <form class="form-inline" method='post' name='theform' action='<?php echo attr($pickerUrl); ?>'>
        <div class="col-sm-12">
                <div class="input-group">
                <input type="hidden" name='isfav' value='<?php echo attr($getParams->getString('ordLookup')); ?>' />
                <input class="form-control" id='search_term' name='search_term' value='<?php echo attr($postParams->getString('search_term')); ?>' title='<?php echo xla('Any part of the desired code or its description'); ?>' placeholder="<?php echo xla('Search for') ?>&hellip;"/>
                <span class="input-group-append">
                    <button type="submit" class="btn btn-primary btn-search" name='bn_search' value="true"><?php echo xlt('Search'); ?></button>
                        <?php if (!$addFavorite) { ?>
                        <button type="submit" class="btn btn-primary btn-search" name='bn_grpsearch' value="true"><?php echo xlt('Favorites'); ?></button>
                        <?php } ?>
                    <button type="button" class="btn btn-danger btn-delete" onclick="selcode(0)"><?php echo xlt('Erase'); ?></button>
                    </span>
            </div>
        </div>
        <?php if ($postParams->getString('bn_search') !== '' || $postParams->getString('bn_grpsearch') !== '') { ?>
            <div class="table-responsive mt-3">
                <table class="table table-striped table-sm">
                    <thead>
                    <th><?php echo xlt('Type'); ?></th>
                    <th><?php echo xlt('Code'); ?></th>
                    <th><?php echo xlt('Description'); ?></th>
                    </thead>
                    <?php
                    if ($labid === null) {
                        echo '<tr><td colspan="3">' . xlt('No lab is selected. Choose a lab before searching.') . '</td></tr>';
                    }
                    $ord = $postParams->has('bn_search') ? 'ord' : 'fgp';
                    $sub = '';
                    if ($ord === 'ord') {
                        $sub = "OR procedure_type LIKE 'pro'";
                    }
                    $search_term = '%' . $postParams->getString('search_term') . '%';
                    $query = "SELECT procedure_type_id, procedure_code, procedure_type, name " .
                        "FROM procedure_type WHERE " .
                        "lab_id = ? AND " .
                        "(procedure_type LIKE ? $sub) AND " .
                        "activity = 1 AND " .
                        "(procedure_code LIKE ? OR name LIKE ?) " .
                        "ORDER BY seq, procedure_code";
                    $res = $labid === null ? null : sqlStatement($query, [$labid, $ord, $search_term, $search_term]);

                    while ($res !== null && ($row = sqlFetchArray($res))) {
                        $itertypeid = $row['procedure_type_id'];
                        $itertype = strtoupper((string) $row['procedure_type']);
                        $itercode = $row['procedure_code'];
                        $itertext = trim((string) $row['name']);
                        $anchor = "<a href='' onclick='return selcode(" . attr_js($itertypeid) . ")'>";
                        echo " <tr>";
                        echo "  <td>$anchor" . text($itertype) . "</a></td>\n";
                        echo "  <td>$anchor" . text($itercode) . "</a></td>\n";
                        echo "  <td>$anchor" . text($itertext) . "</a></td>\n";
                        echo " </tr>";
                    } ?>
                </table>
            </div>
        <?php } ?>

    </form>
</div>
</body>
</html>
