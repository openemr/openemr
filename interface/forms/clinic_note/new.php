<?php

/**
 * clinic_note new.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Daniel Ehrlich <daniel.ehrlich1@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2005 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2018-2021 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018 Daniel Ehrlich <daniel.ehrlich1@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../globals.php");

use ESign\Api;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Forms\EncounterSensitivityGuard;
use OpenEMR\Common\Forms\FormAclGuard;
use OpenEMR\Common\Forms\FormLockGuard;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\ValidationUtils;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FormService;

FormAclGuard::assertCanView('clinic_note');

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$rootdir = OEGlobalsBag::getInstance()->getString('rootdir');
$pid = PatientSessionUtil::getPid();
$encounter = EncounterSessionUtil::getEncounter();
$userauthorized = PatientSessionUtil::getUserAuthorized();

$row = [];

if (! $encounter) { // comes from globals.php
    die("Internal error: we do not seem to be in an encounter!");
}

// A new note posts back with an empty id.
$formid = ValidationUtils::parsePositiveInt(CurrentRequest::get()->query->getString('id')) ?? 0;
EncounterFormAccess::assertFormBelongsToSessionPatient($formid, 'clinic_note');
$noteEncounter = EncounterFormAccess::fetchFormOwner($formid, 'clinic_note')['encounter'] ?? null;
(new EncounterSensitivityGuard())->requireMayOpenForm($pid, $formid, $noteEncounter, $encounter);

$session = SessionWrapperFactory::getInstance()->getActiveSession();
// If Save was clicked, save the info.
//
if (!InputString::isBlank(CurrentRequest::get()->request, 'bn_save')) {
    FormAclGuard::assertCanSave('clinic_note', $formid);
    $fu_timing = InputString::of(CurrentRequest::get()->request, 'fu_timing');
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    require_once $srcdir . '/ESign/Api.php';
    (new FormLockGuard(new Api()))->assertNotLocked($formid, 'clinic_note');

 // If updating an existing form...
 //
    if ($formid) {
        $query = "UPDATE form_clinic_note SET
         history = ?,
         examination = ?,
         plan = ?,
         followup_required = ?,
         followup_timing = ?
         WHERE id = ?";

        sqlStatement($query, [InputString::of(CurrentRequest::get()->request, 'form_history'), InputString::of(CurrentRequest::get()->request, 'form_examination'), InputString::of(CurrentRequest::get()->request, 'form_plan'), rbvalue('fu_required'), $fu_timing, $formid]);
    } else { // If adding a new form...
        $query = "INSERT INTO form_clinic_note ( " .
         "history, examination, plan, followup_required, followup_timing
         ) VALUES ( ?, ?, ?, ?, ? )";

        $newid = sqlInsert($query, [InputString::of(CurrentRequest::get()->request, 'form_history'), InputString::of(CurrentRequest::get()->request, 'form_examination'), InputString::of(CurrentRequest::get()->request, 'form_plan'), rbvalue('fu_required'), $fu_timing]);
        (new FormService())->addForm($encounter, "Clinic Note", $newid, "clinic_note", $pid, $userauthorized);
    }

    formHeader("Redirecting....");
    formJump();
    formFooter();
    exit;
}

if ($formid) {
    $row = sqlQuery("SELECT * FROM form_clinic_note WHERE " .
    "id = ? AND activity = '1'", [$formid]);
}
?>
<html>
<head>
    <?php Header::setupHeader(); ?>

</head>

<body bgcolor="#dddddd" topmargin="0" rightmargin="0" leftmargin="2"
 bottommargin="0" marginwidth="2" marginheight="0">
<form method="post" action="<?php echo attr($rootdir . '/forms/clinic_note/new.php?' . QueryString::build(['id' => $formid])) ?>"
 onsubmit="return top.restoreSession()">
<input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />

<center>

<p>
<table border='1' width='95%'>

 <tr bgcolor='#dddddd'>
  <td colspan='2' align='center'><b><?php echo xlt("This Encounter"); ?></b></td>
 </tr>

 <tr>
  <td width='5%'  nowrap> <?php echo xlt("History"); ?> </td>
  <td width='95%' nowrap>
   <textarea name='form_history' rows='7' style='width:100%'><?php echo text($row['history'] ?? '') ?></textarea>
  </td>
 </tr>

 <tr>
  <td nowrap> <?php echo xlt("Examination"); ?> </td>
  <td nowrap>
   <textarea name='form_examination' rows='7' style='width:100%'><?php echo text($row['examination'] ?? '') ?></textarea>
  </td>
 </tr>

 <tr>
  <td nowrap> <?php echo xlt("Plan"); ?> </td>
  <td nowrap>
   <textarea name='form_plan' rows='7' style='width:100%'><?php echo text($row['plan'] ?? '') ?></textarea>
  </td>
 </tr>

 <tr>
  <td nowrap><?php echo xlt("Follow Up"); ?></td>
  <td nowrap>
   <table width='100%'>
    <tr>
     <td width='5%' nowrap>
        <?php echo rbinput('fu_required', '1', xl('Required in') . ':', 'followup_required') ?>
     </td>
     <td nowrap>
      <input type='text' name='fu_timing' size='10' style='width:100%'
       title='<?php echo xla("When to follow up"); ?>'
       value='<?php echo attr($row['followup_timing'] ?? '') ?>' />
     </td>
    </tr>
    <tr>
     <td colspan='2' nowrap>
        <?php echo rbinput('fu_required', '2', xl('Pending investigation'), 'followup_required') ?>
     </td>
    </tr>
    <tr>
     <td colspan='2' nowrap>
        <?php echo rbinput('fu_required', '0', xl('None required'), 'followup_required') ?>
     </td>
    </tr>
   </table>
  </td>
 </tr>

</table>

<p>
<input type='submit' name='bn_save' value='<?php echo xla("Save"); ?>' />
&nbsp;
<input type='button' value='<?php echo xla("Cancel"); ?>' onclick="parent.closeTab(window.name, false)" />
</p>

</center>

</form>
</body>
</html>
