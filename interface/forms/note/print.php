<?php

/*
 * Work/School Note Form print.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Nikolai Vitsyn
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2004-2005 Nikolai Vitsyn
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


require_once(__DIR__ . "/../../globals.php");

use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputInt;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();

$session = SessionWrapperFactory::getInstance()->getActiveSession();

$returnurl = 'encounter_top.php';
$provider_results = sqlQuery("select fname, lname from users where username=?", [$session->get('authUser')]);

/* name of this form */
$form_name = "note";

$formIdInput = InputInt::of(CurrentRequest::get()->query, 'id');
$formId = is_int($formIdInput) && $formIdInput >= 0 ? $formIdInput : 0;
EncounterFormAccess::assertFormBelongsToSessionPatient($formId, $form_name);

// get the record from the database
$obj = [];
if ($formId > 0) {
    $obj = formFetch("form_" . $form_name, $formId);
}

?>
<html><head>
<title><?php echo "Form: note"?></title>

<?php Header::setupHeader(); ?>

</head>
<body class="body_top">

<form method=post action="">
<span class="title"><?php echo xlt('Work/School Note'); ?></span><br /><br />
<?php echo xlt('Printed'); ?> <?php echo text(dateformat()); ?>
<br /><br />
<select name="note_type">
<option value="WORK NOTE" <?php if ($obj['note_type'] == "WORK NOTE") {
    echo " SELECTED";
                          } ?>><?php echo xlt('WORK NOTE'); ?></option>
<option value="SCHOOL NOTE" <?php if ($obj['note_type'] == "SCHOOL NOTE") {
    echo " SELECTED";
                            } ?>><?php echo xlt('SCHOOL NOTE'); ?></option>
</select>
<br />
<b><?php echo xlt('MESSAGE:'); ?></b>
<br />
<div style="border: 1px solid black; padding: 5px; margin: 5px;"><?php echo text($obj["message"]);?></div>
<br /><br />

<table>
<tr><td>
<span class=text><?php echo xlt('Doctor:'); ?> </span><input type=text name="doctor" value="<?php echo attr($obj["doctor"]);?>">
</td><td>
<span class="text"><?php echo xlt('Date'); ?></span>
   <input type='text' size='10' name='date_of_signature' id='date_of_signature'
    value='<?php echo attr(oeFormatShortDate($obj['date_of_signature'])); ?>'
    />
</td></tr>
</table>

</form>

</body>

<script>
// jQuery stuff to make the page a little easier to use

$(function () {
    var win = top.printLogPrint ? top : opener.top;
    win.printLogPrint(window);
});

</script>

</html>
