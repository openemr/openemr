<?php

/**
 * This program creates the misc_billing_form
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Terry Hill <terry@lilysystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Ranganath Pathak <pathak@scrs1.org>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2007 Bo Huynh
 * @copyright Copyright (c) 2016 Terry Hill <terry@lillysystems.com>
 * @copyright Copyright (c) 2017-2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2017-2021 Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2018 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2019 Ranganath Pathak <pathak@scrs1.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once(__DIR__ . "/../../globals.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Billing\MiscBillingOptions;
use OpenEMR\Billing\PayerClaimNumber;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\EncounterSensitivityGuard;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\ValidationUtils;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\OeUI\OemrUI;

// Hoist legacy `globals.php` locals so PHPStan can see them (#11792 Phase 5).
$srcdir = OEGlobalsBag::getInstance()->getSrcDir();
$rootdir = OEGlobalsBag::getInstance()->getString('rootdir');
$pid = PatientSessionUtil::getPid();
$encounter = EncounterSessionUtil::getEncounter();

require_once("$srcdir/options.inc.php");

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$request = CurrentRequest::get();
$isBilling = $request->query->has('isBilling');

if ($isBilling) {
    // The billing report opens this for any claim's patient and encounter.
    // Switching to another patient or encounter needs a CSRF token in the link.
    $billPid = $request->query->getInt('pid');
    $billEncounter = $request->query->getInt('enc');
    PatientSessionUtil::requireCsrfForLinkSwitch($request, $billPid, $billEncounter);
    // The switch makes this the session's encounter, which every encounter form then shows.
    (new EncounterSensitivityGuard())->requireMayOpen($billPid, $billEncounter);

    // setpid() clears the global $encounter when the patient changes, so the
    // link's encounter is kept in its own variable until the switch is done.
    SessionUtil::setSession('billpid', $billPid);
    if ($billPid !== PatientSessionUtil::getPid()) {
        setpid($billPid);
    }

    SessionUtil::setSession('billencounter', $billEncounter);
    if ($billEncounter !== EncounterSessionUtil::getEncounter()) {
        setencounter($billEncounter);
    }
    $pid = $billPid;
    $encounter = $billEncounter;
} elseif ($session->has('billencounter')) {
    SessionUtil::unsetSession(['billpid', 'billencounter']);
}

$MBO = new MiscBillingOptions();

if (!$encounter) { // comes from globals.php
    die(xlt("Internal error: we do not seem to be in an encounter!"));
}
// only one misc billing form per encounter so grab if exists
$formid = $request->query->getInt('id');
if (empty($formid)) {
    $mboId = ValidationUtils::parsePositiveInt(
        QueryUtils::fetchSingleValue('SELECT `id` FROM `form_misc_billing_options` WHERE `encounter` = ?', 'id', [$encounter])
    );
    if ($mboId !== null) {
        $formid = $mboId;
    }
}
$fetched = $formid ? formFetch("form_misc_billing_options", $formid) : [];
$obj = is_array($fetched) ? $fetched : [];

// The ICN box, offering the claim numbers from this encounter's posted remits.
$icnValue = $obj['icn_resubmission_number'] ?? '';
$icnBoxHtml = ServiceContainer::getTwig()->render(
    'billing/misc_billing_options_icn.html.twig',
    [
        'value' => is_string($icnValue) ? $icnValue : '',
        'payerClaimNumbers' => PayerClaimNumber::forEncounter(
            PatientSessionUtil::getPid(),
            EncounterSessionUtil::getEncounter()
        ),
    ]
);
?>
<html>
<head>
    <?php Header::setupHeader(['datetime-picker', 'opener']); ?>
    <title><?php echo xlt('Miscellaneous Billing Options for HCFA-1500'); ?></title>
    <?php
    $arrOeUiSettings = [
        'heading_title' => xl('Miscellaneous Billing Options for HCFA-1500'),
        'include_patient_name' => true,// use only in appropriate pages
        'expandable' => false,
        'expandable_files' => [""],// all file names need suffix _xpd
        'action' => "",// conceal, reveal, search, reset, link or back
        'action_title' => "",
        'action_href' => "",// only for actions - reset, link or back
        'show_help_icon' => true,
        'help_file_name' => "cms_1500_help.php"
    ];
    $oemr_ui = new OemrUI($arrOeUiSettings);
    ?>
</head>
<body>
    <div id="container_div" class="<?php echo attr($oemr_ui->oeContainer()); ?> mt-3">
        <div class="row">
            <div class="col-sm-12">
                <?php echo  $oemr_ui->pageHeading() . "\r\n"; ?>
            <form method=post <?php echo "name='my_form' " . "action='" . attr($rootdir . '/forms/misc_billing_options/save.php?' . QueryString::build(['id' => $formid])) . "'\n"; ?>>
                <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
                <fieldset>
                    <legend><?php echo xlt('Select Options for Current Encounter') ?></legend>
                    <div class="container">
<!-- ai generated code by google-labs-jules starts -->
                        <span class="text"><?php echo xlt('Select Yes/No where appropriate'); ?><br /><br /></span>
                        <div class="form-group">
                            <label for="employment_related"><?php echo xlt('Box 10 A. Employment related'); ?>:</label>
                            <select name="employment_related" id="employment_related" class="form-control">
                                <option value="" <?php
                                if (empty($obj['employment_related']) || !in_array($obj['employment_related'], ['0', '1'])) {
                                    echo "selected";
                                }
                                ?>>-- <?php echo xlt('Select'); ?> --</option>
                                <option value="1" <?php
                                if (!empty($obj['employment_related']) && $obj['employment_related'] == "1") {
                                    echo "selected";
                                }
                                ?>><?php echo xlt('Yes'); ?></option>
                                <option value="0" <?php
                                if (isset($obj['employment_related']) && $obj['employment_related'] == "0") {
                                    echo "selected";
                                }
                                ?>><?php echo xlt('No'); ?></option>
                            </select>
<!-- ai gen'ed code ends -->
                        </div>
                        <div class="form-row mt-3">
                            <div class="col-md">
<!-- ai generated code by google-labs-jules starts -->
                                <label for="auto_accident"><?php echo xlt('Box 10 B. Auto Accident'); ?>:</label>
                                <select name="auto_accident" id="auto_accident" class="form-control">
                                    <option value="" <?php
                                    if (empty($obj['auto_accident']) || !in_array($obj['auto_accident'], ['0', '1'])) {
                                        echo "selected";
                                    }
                                    ?>>-- <?php echo xlt('Select'); ?> --</option>
                                    <option value="1" <?php
                                    if (!empty($obj['auto_accident']) && $obj['auto_accident'] == "1") {
                                        echo "selected";
                                    }
                                    ?>><?php echo xlt('Yes'); ?></option>
                                    <option value="0" <?php
                                    if (isset($obj['auto_accident']) && $obj['auto_accident'] == "0") {
                                        echo "selected";
                                    }
                                    ?>><?php echo xlt('No'); ?></option>
                                </select>
                            </div>
                            <div class="col-md">
                                <label for="box10bstate"><?php echo xlt('State'); ?>:</label>
<!-- ai gen'ed code ends -->
                                <input type="text" class="form-control" name="accident_state" id="box10bstate" size="1"
                                    value="<?php echo attr($obj["accident_state"] ?? ''); ?>" />
                            </div>
                        </div>
                        <div class="form-group">
<!-- ai generated code by google-labs-jules starts -->
                            <label for="other_accident"><?php echo xlt('Box 10 C. Other Accident'); ?>:</label>
                            <select name="other_accident" id="other_accident" class="form-control">
                                <option value="" <?php
                                if (empty($obj['other_accident']) || !in_array($obj['other_accident'], ['0', '1'])) {
                                    echo "selected";
                                }
                                ?>>-- <?php echo xlt('Select'); ?> --</option>
                                <option value="1" <?php
                                if (!empty($obj['other_accident']) && $obj['other_accident'] == "1") {
                                    echo "selected";
                                }
                                ?>><?php echo xlt('Yes'); ?></option>
                                <option value="0" <?php
                                if (isset($obj['other_accident']) && $obj['other_accident'] == "0") {
                                    echo "selected";
                                }
                                ?>><?php echo xlt('No'); ?></option>
                            </select>
                        </div>
                        <div class="form-row mt-3">
                            <div class="col-md">
                                <label for="box10d"><?php echo xlt('Box 10 D. Claim Codes (Designated by NUCC)'); ?></label>
<!-- ai gen'ed code ends -->
                                <input type="text" class="form-control" name="medicaid_referral_code" id="box10d"
                                    value="<?php echo attr($obj["medicaid_referral_code"] ?? ''); ?>" />
                            </div>
                            <div class="col-md">
                                <label><?php echo xlt('EPSDT'); ?> :</label>
                                <input type="checkbox" name="epsdt_flag" id="box10depsdt" value="1"
                                    <?php
                                    if (!empty($obj['epsdt_flag']) && ($obj['epsdt_flag'] == "1")) {
                                        echo "checked";
                                    } ?> />
                            </div>
                        </div>
                        <div class="form-row mt-3">
                            <div class="col-md">
                                <label><?php echo xlt('Box 14. Onset Date:'); ?></label>
                            </div>
                            <div class="col-md">
                                <?php $onset_date = $obj["onset_date"] ?? null; ?>
                                <input type="text" size="10" class='datepicker form-control' name='onset_date' id='onset_date'
                                    value='<?php echo attr($onset_date); ?>' title='<?php echo xla('yyyy-mm-dd'); ?>' />
                            </div>
                            <div class="col-md">
                                <?php echo $MBO->generateDateQualifierSelect("box_14_date_qual", $MBO->box_14_qualifier_options, $obj); ?>
                            </div>
                        </div>
                        <div class="form-row mt-3">
                            <div class="col-md">
                                <label><?php echo xlt('Box 15. Other Date:'); ?></label>
                            </div>
                            <div class="col-md">
                                <?php $date_initial_treatment = $obj["date_initial_treatment"] ?? null; ?>
                                <input type="text" size="10" class='datepicker form-control' name='date_initial_treatment'
                                    id='date_initial_treatment' value='<?php echo attr($date_initial_treatment); ?>'
                                    title='<?php echo xla('yyyy-mm-dd'); ?>' />
                            </div>
                            <div class="col-md">
                                <?php $MBO->generateDateQualifierSelect("box_15_date_qual", $MBO->box_15_qualifier_options, $obj); ?>
                            </div>
                        </div>
                        <div class="form-row mt-3">
                            <div class="col-md">
                                <label for='off_work_from'>
                                    <?php echo xlt('Box 16. Date unable to work from'); ?>:
                                </label>
                            </div>
                            <div class="col-md">
                                <?php $off_work_from = $obj["off_work_from"] ?? null; ?>
                                <input type="text" class='datepicker form-control' name='off_work_from'
                                id='off_work_from' value='<?php echo attr($off_work_from); ?>'
                                title='<?php echo xla('yyyy-mm-dd'); ?>' />
                            </div>
                            <div class="col-md">
                                <label for='off_work_to'>
                                    <?php echo xlt('Box 16. Date unable to work to'); ?>:
                                </label>
                            </div>
                            <div class="col-md">
                                <?php $off_work_to = $obj["off_work_to"] ?? null; ?>
                                <input type="text" class='datepicker form-control' name='off_work_to' id='off_work_to'
                                    value='<?php echo attr($off_work_to); ?>' title='<?php echo xla('yyyy-mm-dd'); ?>' />
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-inline"><?php echo xlt('Box 17. Provider') ?>:</label>
                            <?php
                            // The form's own provider, falling back to the patient's
                            // referring provider. Either can be absent: the select posts an
                            // empty string when nothing is chosen, which the int column
                            // stores as 0, and patient_data.ref_providerID is nullable.
                            $boxSeventeenProvider = MiscBillingOptions::providerId($obj["provider_id"] ?? null)
                                ?? MiscBillingOptions::providerId(getPatientData($pid, "ref_providerID")['ref_providerID'] ?? null);
                            $MBO->genReferringProviderSelect('provider_id', '-- ' . xl("Please Select") . ' --', $boxSeventeenProvider); ?>
                        </div>
                        <div class="form-group">
                            <label class="form-inline"><?php echo xlt('Box 17. Provider Qualifier'); ?>:</label>
<!-- ai generated code by google-labs-jules starts -->
                            <?php echo generate_select_list('provider_qualifier_code', 'provider_qualifier_code', ($obj["provider_qualifier_code"] ?? null), xlt('Provider Qualifier Code'), ' ', '', '', '', null, false, '', true); ?>
<!-- ai gen'ed code ends -->
                        </div>
                        <div class="form-row mt-3">
                            <div class="col-md">
                                <label for='hospitalization_date_from'>
                                    <?php echo xlt('Box 18. Hospitalization date from'); ?>:
                                </label>
                            </div>
                            <div class="col-md">
                                <?php $hospitalization_date_from = $obj["hospitalization_date_from"] ?? null; ?>
                                <input type="text" class='datepicker form-control' name='hospitalization_date_from'
                                    id='hospitalization_date_from' value='<?php echo attr($hospitalization_date_from); ?>'
                                    title='<?php echo xla('yyyy-mm-dd'); ?>' />
                            </div>
                            <div class="col-md">
                                <label for='off_work_to'>
                                    <?php echo xlt('Box 18. Hospitalization date to'); ?>:
                                </label>
                            </div>
                            <div class="col-md">
                                <?php $hospitalization_date_to = $obj["hospitalization_date_to"] ?? null; ?>
                                <input type="text" class='datepicker form-control' name='hospitalization_date_to'
                                    id='hospitalization_date_to' value='<?php echo attr($hospitalization_date_to); ?>'
                                    title='<?php echo xla('yyyy-mm-dd'); ?>' />
                            </div>
                        </div>
                        <div class="form-row mt-3">
                            <div class="col-md">
<!-- ai generated code by google-labs-jules starts -->
                                <label for="outside_lab"><?php echo xlt('Box 20. Is Outside Lab used?'); ?>:</label>
                                <select name="outside_lab" id="outside_lab" class="form-control">
                                    <option value="" <?php
                                    if (empty($obj['outside_lab']) || !in_array($obj['outside_lab'], ['0', '1'])) {
                                        echo "selected";
                                    }
                                    ?>>-- <?php echo xlt('Select'); ?> --</option>
                                    <option value="1" <?php
                                    if (!empty($obj['outside_lab']) && $obj['outside_lab'] == "1") {
                                        echo "selected";
                                    }
                                    ?>><?php echo xlt('Yes'); ?></option>
                                    <option value="0" <?php
                                    if (isset($obj['outside_lab']) && $obj['outside_lab'] == "0") {
                                        echo "selected";
                                    }
                                    ?>><?php echo xlt('No'); ?></option>
                                </select>
                            </div>
                            <div class="col-md">
                                <label for="lab_amount"><?php echo xlt('Amount Charged'); ?>:</label>
                                <input type="text" size="7" class="form-control" name="lab_amount" id="lab_amount"
                                    value="<?php echo attr($obj["lab_amount"] ?? ''); ?>" />
                            </div>
                        </div>
                        <div class="form-row mt-3">
                            <div class="col-md">
                                <label for="resubmission_code"><?php echo xlt('Box 22. Resubmission Code'); ?>:</label>
                                <input type="text" class="form-control" name="resubmission_code" id="resubmission_code"
                                    value="<?php echo attr($obj["resubmission_code"] ?? ''); ?>" />
                            </div>
                            <div class="col-md">
                                <label><?php echo xlt('Box 22a. Original Ref. No.'); ?>:</label>
                                <input type="text" class="form-control" name="original_reference_number" id="original_reference_number"
                                    value="<?php echo attr($obj["original_reference_number"] ?? ''); ?>" />
                            </div>
                        </div>
                        <div class="form-group mt-3">
                            <label><?php echo xlt('Box 23. Prior Authorization No.'); ?>:</label>
                            <input type="text" class="form-control" name="prior_auth_number" id="prior_auth_number"
                                value="<?php echo attr($obj["prior_auth_number"] ?? ''); ?>" />
                        </div>
                        <div class="form-row mt-3">
                            <div class="col-md">
                                <input type="radio" class="btn-check" name="replacement_claim" id="replacement_claim" autocomplete="Off" value="1"
                                    <?php
                                    if (!empty($obj['replacement_claim']) && ($obj['replacement_claim'] == "1")) {
                                        echo "checked";
                                    } ?> />
                                <label class="btn btn-secondary" for="replacement_claim"><?php echo xlt('X12 only: Replacement Claim'); ?>:</label>

                                <input type="radio" class="btn-check" name="replacement_claim" id="void_claim" autocomplete="Off" value="2"
                                    <?php
                                    if (!empty($obj['replacement_claim']) && ($obj['replacement_claim'] == "2")) {
                                        echo "checked";
                                    } ?> />
                                <label class="btn btn-secondary" for="void_claim"><?php echo xlt('Void Claim'); ?>:</label>

                                <input type="radio" class="btn-check" name="replacement_claim" id="new_claim" autocomplete="Off" value="0"
                                    <?php
                                    if (empty($obj['replacement_claim'])) {
                                        echo "checked";
                                    } ?> />
                                <label class="btn btn-secondary" for="new_claim"><?php echo xlt('New Claim'); ?>:</label>
                            </div>
                            <div class="col-md">
                                <?php echo $icnBoxHtml; ?>
                            </div>
                        </div>
                    </div>
                </fieldset>
                <fieldset>
                    <legend><?php echo xlt('Additional Notes'); ?></legend>
                    <div class="container">
                        <div class="form-group">
                            <textarea name="comments" id="comments" class="form-control" cols="80"
                                rows="3"><?php echo text($obj["comments"] ?? ''); ?></textarea>
                        </div>
                    </div>
                </fieldset>
                <div class="form-group">
                    <div class="col-sm-12 position-override">
                        <div class="btn-group" role="group">
                            <button type="submit" class="btn btn-primary btn-save save"><?php echo xlt('Save'); ?></button>
                            <button type="button" class="dontsave btn btn-secondary btn-cancel"><?php echo xlt('Cancel'); ?></button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div><!--End of container div-->
<?php $oemr_ui->oeBelowContainerDiv();?>
<script>
    // jQuery stuff to make the page a little easier to use
    $(function () {
        $(".dontsave").click(function () {
            <?php if ($isBilling) { ?>
                dlgclose();
            <?php } else { ?>
                parent.closeTab(window.name, false);
            <?php } ?>
        });

        $('.datepicker').datetimepicker({
            <?php $datetimepicker_timepicker = false; ?>
            <?php $datetimepicker_showseconds = false; ?>
            <?php $datetimepicker_formatInput = false; ?>
            <?php require(OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php'); ?>
            <?php // can add any additional javascript settings to datetimepicker here; need to prepend first setting with a comma ?>
        });
    });

    $(function () {
        $('select').addClass("form-control");
    });
</script>
</body>
</html>
