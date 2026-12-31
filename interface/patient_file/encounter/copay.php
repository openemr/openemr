<?php

/**
 * copay.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// TODO: Code cleanup

require_once("../../globals.php");
$session = \OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getActiveSession();
$pid = $session->get('pid', 0);

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

// The copay list is part of the coding screens (coding.php)
if (!AclMain::aclCheckCore('encounters', 'coding_a') && !AclMain::aclCheckCore('encounters', 'coding')) {
    AccessDeniedHelper::deny('Coding not authorized');
}


// This may be more appropriate to move to the library
// later
function getInsuranceCompanies($pid): array
{
    $res = sqlStatement("SELECT * FROM insurance_data WHERE pid = ? " .
    "ORDER BY type ASC, date DESC", [$pid]);
    $prevtype = '';
    $all = [];
    for ($iter = 0; $row = sqlFetchArray($res); $iter++) {
        if (strcmp((string) $row['type'], (string) $prevtype) == 0) {
            continue;
        }

        $prevtype = $row['type'];
        $all[$iter] = $row;
    }

    return $all;
}

// the number of rows to display before resetting and starting a new column:
$N = 10
?>
<html>
<head>
<script>
function cleartext(atrib)
{
document.copay_form.code.value=document.copay_form.codeH.value;
document.copay_form.codeH.value="";
}
</script>


<?php Header::setupHeader(); ?>
</head>
<body class="body_bottom">

<table class="table-borderless h-100" cellspacing='0' cellpadding='0'>
<tr>

<td class="align-top">

<dl>

<form method='post' name='copay_form' action="<?php echo attr('diagnosis.php?' . QueryString::build(['mode' => 'add', 'type' => 'COPAY', 'text' => 'copay', 'csrf_token_form' => CsrfUtils::collectCsrfToken(session: $session)])); ?>"
 target='Diagnosis' onsubmit='return top.restoreSession()'>

<dt><span class='title'><?php echo xlt('Copay'); ?></span></dt>

<br />
<input type='hidden' name='code' />
<span class='text'><?php echo xlt('$'); ?> </span><input type='entry' name='codeH' value='' size='5' />

<input type="SUBMIT" value="<?php echo xla('Save');?>" onclick="cleartext('clear')"><br /><br />


<div<?php if (OEGlobalsBag::getInstance()->getBoolean('simplified_copay')) {
    echo " class='d-none'";
    } ?>>
<input type="radio" name="payment_method" value="cash" checked><?php echo xlt('cash'); ?>
<input type="radio" name="payment_method" value="credit card"><?php echo xlt('credit'); ?>
<input type="radio" name="payment_method" value="check"><?php echo xlt('check'); ?>
<input type="radio" name="payment_method" value="other"><?php echo xlt('other'); ?><br /><br />
<input type="radio" name="payment_method" value="insurance"><?php echo xlt('insurance'); ?>
<?php
if ($ret = getInsuranceCompanies($pid)) {
    echo "<select name='insurance_company'>\n";
    foreach ($ret as $iter) {
        $plan_name = trim((string) $iter['plan_name']);
        if ($plan_name != '') {
            echo "<option value='"
            . attr($plan_name)
            . "'>" . text($plan_name) . "\n";
        }
    }

    echo "</select>\n";
}
?>
<br /><br />
<input type="radio" name="payment_method" value="write off"><?php echo xlt('write off'); ?>

</div>

</form>

</dl>

</td>
</tr>
</table>

</body>
</html>
