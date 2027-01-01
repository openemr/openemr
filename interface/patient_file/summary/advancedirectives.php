<?php

/**
 * Advance directives gui.
 *
 * @package OpenEMR
 * @link    https://www.open-emr.org
 * @author  Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2017-2018 Brady Miller <brady.g.miller@gmail.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../globals.php");
$session = \OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getActiveSession();
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir() . "/options.inc.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\UserService;

// The advance directive status is part of the patient's demographics.
if (!AclMain::aclCheckCore('patients', 'demo')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/demo: Advance Directives", xl("Advance Directives"));
}

$pid = PatientSessionUtil::getPid();
$request = CurrentRequest::get();

$form_yesno = $request->request->getString('form_yesno');
if ($form_yesno !== '') {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    if (!AclMain::aclCheckCore('patients', 'demo', '', ['write', 'addonly'])) {
        AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/demo write: Advance Directives", xl("Advance Directives"));
    }

    $form_adreviewed = DateTimeToYYYYMMDDHHMMSS($request->request->getString('form_adreviewed'));
    $previous = QueryUtils::querySingleRow("SELECT completed_ad, ad_reviewed FROM patient_data WHERE pid = ?", [$pid]);
    QueryUtils::sqlStatementThrowException(
        "UPDATE patient_data SET completed_ad = ?, ad_reviewed = ?, advance_directive_user_authenticator = ? WHERE pid = ?",
        [$form_yesno, $form_adreviewed, $session->get('authUserID'), $pid]
    );
    $previousCompleted = is_array($previous) && is_string($previous['completed_ad'] ?? null) ? $previous['completed_ad'] : '';
    $previousReviewed = is_array($previous) && is_string($previous['ad_reviewed'] ?? null) ? $previous['ad_reviewed'] : '';
    $authUser = $session->get('authUser');
    $authProvider = $session->get('authProvider');
    EventAuditLogger::getInstance()->newEvent(
        'patient-record-update',
        is_string($authUser) ? $authUser : '',
        is_string($authProvider) ? $authProvider : '',
        1,
        sprintf(
            'Advance directive changed from completed "%s" reviewed "%s" to completed "%s" reviewed "%s"',
            $previousCompleted,
            $previousReviewed,
            $form_yesno,
            $form_adreviewed
        ),
        $pid
    );
    // Close this window and refresh the calendar display.
    echo "<html><head>\n";
    Header::setupHeader(['opener']);
    echo "</head><body>\n<script>\n"
        . " if (!opener.closed && opener.refreshme) opener.refreshme();\n"
        . " dlgclose();\n"
        . "</script>\n</body>\n</html>\n";
    exit();
}

$sql = "select completed_ad, ad_reviewed from patient_data where pid = ?";
$userService = new UserService();
$userRecord = $userService->getUser($session->get('authUserID'));
$myrow = sqlQuery($sql, [$pid]);
$form_completedad = '';
$form_adreviewed = '';
if ($myrow) {
    $form_completedad = $myrow['completed_ad'];
    $form_adreviewed = $myrow['ad_reviewed'];
}
$web_root = OEGlobalsBag::getInstance()->getWebRoot();
?>

<html>
<head>
    <title><?php echo xlt('Advance Directives'); ?></title>

    <?php Header::setupHeader(['datetime-picker','opener']); ?>

    <script>
        function validate(f) {
            if (f.form_adreviewed.value == "") {
                  alert(<?php echo xlj('Please enter a date for Last Reviewed.'); ?>);
                  f.form_adreviewed.focus();
                  return false;
            }
            return true;
        }

        $(function () {
            $("#cancel").click(function() { dlgclose(); });

            $('.datetimepicker').datetimepicker({
                <?php $datetimepicker_timepicker = true; ?>
                <?php $datetimepicker_showseconds = true; ?>
                <?php $datetimepicker_formatInput = true; ?>
                <?php require(OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php'); ?>
                <?php // can add any additional javascript settings to datetimepicker here; need to prepend first setting with a comma ?>
            });
        });
    </script>
</head>

<body class="body_top">
    <div class="container">
        <div class="row">
            <div class="col-12">
                <h3><?php echo xlt('Advance Directives'); ?></h3>
            </div>
        </div>
        <div class="row">
            <div class="col-12">
                <form action='advancedirectives.php' method='post' onsubmit='return validate(this)'>
                    <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
                    <div class="form-group">
                        <label for="form_yesno"><?php echo xlt('Completed'); ?></label>
                        <?php generate_form_field(['data_type' => 1,'field_id' => 'yesno','list_id' => 'yesno','empty_title' => 'SKIP'], $form_completedad); ?>
                    </div>
                    <div class="form-group">
                        <label for="form_adreviewed"><?php echo xlt('Last Reviewed'); ?></label>
                        <?php generate_form_field(['data_type' => 4,'field_id' => 'adreviewed', 'edit_options' => 'F'], $form_adreviewed); ?>
                    </div>
                    <div class="form-group">
                        <div class="btn-group" role="group">
                            <button type="submit" id="create" class="btn btn-secondary btn-save"><?php echo xla('Save'); ?></button>
                            <button type="button" id="cancel" class="btn btn-link btn-cancel"><?php echo xla('Cancel'); ?></button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
        <hr>
        <div class="row">
            <div class="col-12">
                <?php
                $query = "SELECT id FROM categories WHERE name='Advance Directive'";
                $myrow2 = sqlQuery($query);
                if ($myrow2) {
                    $parentId = $myrow2['id'];
                    $query = "SELECT id, name FROM categories WHERE parent = ?";
                    $resNew1 = sqlStatement($query, [$parentId]);
                    while ($myrows3 = sqlFetchArray($resNew1)) {
                        $categoryId = $myrows3['id'];
                        $nameDoc = $myrows3['name'];
                        $query = "SELECT documents.date, documents.id " .
                                 "FROM documents " .
                                 "INNER JOIN categories_to_documents " .
                                 "ON categories_to_documents.document_id=documents.id " .
                                   "WHERE categories_to_documents.category_id=? " .
                                   "AND documents.foreign_id=? AND documents.deleted = 0 " .
                                "ORDER BY documents.date DESC";
                        $resNew2 = sqlStatement($query, [$categoryId, $pid]);
                          $counterFlag = false; // flag used to check for empty categories
                        while ($myrows4 = sqlFetchArray($resNew2)) {
                            $dateTimeDoc = $myrows4['date'];
                            $idDoc = $myrows4['id'];
                            ?>
                            <br />
                            <a href='<?php echo attr($web_root . '/controller.php?' . QueryString::buildUntyped(['controller' => 'document', 'action' => 'retrieve', 'patient_id' => $pid, 'document_id' => $idDoc, 'as_file' => 'true'])); ?>'>
                                <?php echo text(xl_document_category($nameDoc)); ?>
                            </a>
                            <?php echo text($dateTimeDoc);
                                $counterFlag = true;
                        }

                          // if no associated docs with category then show it's empty
                        if (!$counterFlag) {
                            ?>
                            <br /><?php echo text($nameDoc); ?><span style='color:red;'>[<?php echo xlt('EMPTY'); ?>]</span>
                            <?php
                        }
                    }
                }
                ?>
            </div>
        </div>
        <?php if (empty($userRecord['npi'])) : ?>
        <!-- API will not be able to provide the legal attestation for which user that reviewed this information without a valid medical license number (NPI) -->
        <div class="row mt-2">
            <div class="col-12 alert-danger">
                <p><?php echo xlt("No national provider number is setup for your account."); ?></p>
                <p><?php echo xlt("The system will not be able to provide legal attestation that you have reviewed this information without a valid national provider number."); ?></p>
            </div>
        </div>
        <?php endif; ?>
    </div>
</body>
</html>
