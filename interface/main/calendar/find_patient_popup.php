<?php

/**
 * Patient finder popup, called when adding/editing a calendar event and from other patient pickers.
 * It also answers the live patient search (PatientLookupEndpoint) of the popup and the
 * appointment dialog's Patient box. With Live Patient Search off (gbl_live_patient_search), it
 * is the Search by form and results table it was before.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2005-2007 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once('../../globals.php');

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Patient\Lookup\PatientLookup;
use OpenEMR\Patient\Lookup\PatientLookupEndpoint;
use OpenEMR\Patient\Lookup\PatientLookupRestriction;
use OpenEMR\Patient\Lookup\PatientLookupTerm;
use OpenEMR\Services\PatientFinder\PatientFinderQueryBuilder;
use Symfony\Component\HttpFoundation\Response;

// The search returns patient demographics, so it takes the demographics permission.
if (!AclMain::aclCheckCore('patients', 'demo')) {
    AccessDeniedHelper::denyWithTemplate('find_patient_popup.php: patients/demo required', xl('Patient Finder'));
}

$request = CurrentRequest::get();
$session = SessionWrapperFactory::getInstance()->getActiveSession();
$globals = OEGlobalsBag::getInstance();
$minLength = PatientLookupTerm::minLength($globals->getInt('gbl_live_patient_search_min_chars', PatientLookupTerm::MIN_LENGTH));

if ($request->request->has(PatientLookupEndpoint::FIELD)) {
    $authUser = $session->get('authUser');
    (new PatientLookupEndpoint(
        new PatientLookup(
            $globals->getKernel()->getEventDispatcher(),
            new PatientFinderQueryBuilder(),
            PatientLookupRestriction::fromSettings(
                $globals->getString('pt_restrict_field'),
                $globals->getBoolean('pt_restrict_admin'),
                $globals->getBoolean('pt_restrict_by_id'),
                is_string($authUser) ? $authUser : '',
                static fn(string $field): string => escape_sql_column_name($field, ['patient_data'], false, true),
            ),
            QueryUtils::fetchRecords(...),
        ),
        static fn(string $token): bool => CsrfUtils::verifyCsrfToken($token, $session),
        static function (string $date): string {
            $shown = oeFormatShortDate($date);
            return is_string($shown) ? $shown : $date;
        },
        $minLength,
    ))->respond($request)->send();
    exit();
}

if ($globals->getBoolean('gbl_live_patient_search')) {
    (new Response(ServiceContainer::getTwig()->render('patient/find_patient_popup.html.twig', [
        'webroot' => $globals->getWebRoot(),
        'csrfToken' => CsrfUtils::collectCsrfToken($session),
        'minLength' => $minLength,
        'assetVersion' => $globals->getString('v_js_includes'),
        // ViSolve: the "add a new patient" link asks the opener to add one (res=noresult).
        'noResult' => $request->query->has('res'),
        // VicarePlus: pflag hides the link.
        'canAddPatient' => !$request->query->has('pflag') && AclMain::aclCheckCore('patients', 'demo', '', ['write', 'addonly']),
    ])))->send();
    exit();
}

// Live Patient Search is off: the Search by form and results table.
$isSearch = $request->request->has('searchparm');
$searchby = $request->request->getString('searchby');
$searchparm = trim($request->request->getString('searchparm'));
$pflag = $request->query->has('pflag');

$info_msg = "";

// If we are searching, search.
// first set $result to empty
$result = "";
if ($searchby !== '' && $searchparm !== '') {

    if ($searchby === "Last") {
        $result = getPatientLnames("$searchparm", "*");
    } elseif ($searchby === "Phone") {                  // (CHEMED) Search by phone number
        $result = getPatientPhone("$searchparm", "*");
    } elseif ($searchby === "ID") {
        $result = getPatientId("$searchparm", "*");
    } elseif ($searchby === "DOB") {
        $result = getPatientDOB(DateToYYYYMMDD($searchparm), "*");
    } elseif ($searchby === "SSN") {
        $result = getPatientSSN("$searchparm", "*");
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <?php Header::setupHeader(['common', 'datetime-picker', 'opener']); ?>
    <title><?php echo xlt('Patient Finder'); ?></title>

    <style>
      form {
        padding: 0;
        margin: 0;
      }

      #searchCriteria {
        text-align: center;
        width: 100%;
        font-weight: bold;
        padding: 3px;
      }

      #searchResultsHeader {
        width: 100%;
        border-collapse: collapse;
      }

      #searchResults {
        width: 100%;
        border-collapse: collapse;
        background-color: var(--white);
        overflow: auto;
      }

      #searchResults tr {
        cursor: hand;
        cursor: pointer;
      }

      #searchResults td {
        /*font-size: 0.7em;*/
        border-bottom: 1px solid var(--light);
      }

      .billing {
        color: var(--danger);
        font-weight: bold;
      }

      /* for search results or 'searching' notification */
      #searchstatus {
        font-weight: bold;
        font-style: italic;
        color: var(--black);
        text-align: center;
      }

      #searchspinner {
        display: inline;
        visibility: hidden;
      }

      /* highlight for the mouse-over */
      .highlight {
        background-color: #336699;
        color: var(--white);
      }
    </style>

    <!-- ViSolve: Verify the noresult parameter -->
    <?php if ($request->query->has('res')) {
        echo '<script>
    // Pass the variable to parent hidden type and submit
    opener.document.theform.resname.value = "noresult";
    opener.document.theform.submit();
    // Close the window
    window.self.close();
    </script>';
    } ?>
    <!-- ViSolve: Verify the noresult parameter -->
</head>
<body class="body_top">
    <div class="table-responsive-sm">
        <div id="searchCriteria" class="bg-light p-2 pt-3">
            <form method='post' name='theform' id="theform" action='find_patient_popup.php?<?php if ($pflag) {
                echo "pflag=0";
                                                                                           } ?>'>
                <div class="form-row">
                    <label for="searchby" class="col-form-label col-form-label-sm col"><?php echo xlt('Search by:'); ?></label>
                    <select name='searchby' id='searchby' class="form-control form-control-sm col">
                        <option value="Last"><?php echo xlt('Name'); ?></option>
                        <!-- (CHEMED) Search by phone number -->
                        <option value="Phone"<?php if (!empty($searchby) && ($searchby === 'Phone')) {
                            echo ' selected';
                                             } ?>><?php echo xlt('Phone'); ?></option>
                        <option value="ID"<?php if (!empty($searchby) && ($searchby === 'ID')) {
                            echo ' selected';
                                          } ?>><?php echo xlt('ID'); ?></option>
                        <option value="SSN"<?php if (!empty($searchby) && ($searchby === 'SSN')) {
                            echo ' selected';
                                           } ?>><?php echo xlt('SSN'); ?></option>
                        <option value="DOB"<?php if (!empty($searchby) && ($searchby === 'DOB')) {
                            echo ' selected';
                                           } ?>><?php echo xlt('DOB'); ?></option>
                    </select>
                    <label for="searchparm" class="col-form-label col-form-label-sm col"><?php echo xlt('for:'); ?></label>
                    <input type='text' class="form-control form-control-sm col" id='searchparm' name='searchparm' size='12' value='<?php echo attr($searchparm); ?>' title='<?php echo xla('If name, any part of lastname or lastname,firstname'); ?>' />
                    <div class="col">
                        <input class='btn btn-primary btn-sm' type='submit' id="submitbtn" value='<?php echo xla('Search'); ?>' />
                        <div id="searchspinner"><img src="<?php echo OEGlobalsBag::getInstance()->getWebRoot() ?>/interface/pic/ajax-loader.gif" /></div>
                    </div>
                </div>
            </form>
        </div>

        <?php if (!$isSearch) : ?>
            <div id="searchstatus"><?php echo xlt('Enter your search criteria above'); ?></div>
        <?php elseif (!is_countable($result)) : ?>
            <div id="searchstatus" class="alert alert-danger rounded-0"><?php echo xlt('No records found. Please expand your search criteria.'); ?>
                <br />
                <!--VicarePlus :: If pflag is set the new patient create link will not be displayed -->
                <a class="noresult" href='find_patient_popup.php?res=noresult'
                    <?php
                    if ($pflag || (!AclMain::aclCheckCore('patients', 'demo', '', ['write', 'addonly']))) {
                        ?> style="display: none;"
                        <?php
                    }
                    ?> >
                    <?php echo xlt('Click Here to add a new patient.'); ?>
                </a>
            </div>
        <?php elseif (count($result) >= 100) : ?>
            <div id="searchstatus" class="alert alert-danger rounded-0"><?php echo xlt('More than 100 records found. Please narrow your search criteria.'); ?></div>
        <?php elseif (count($result) < 100) : ?>
            <div id="searchstatus" class="alert alert-success rounded-0"><?php echo text(count(is_array($result) ? $result : [])) . ' '; ?><?php echo xlt('records found.'); ?></div>
        <?php endif; ?>

        <?php if (isset($result)) : ?>
            <table class="table table-sm">
                <thead id="searchResultsHeader" class="head">
                <tr>
                    <th class="srName"><?php echo xlt('Name'); ?></th>
                    <th class="srPhone"><?php echo xlt('Home Phone'); ?></th> <!-- (CHEMED) Search by phone number -->
                    <th class="srCellPhone"><?php echo xlt('Cell Phone'); ?></th>
                    <th class="srEmail"><?php echo xlt('Email'); ?></th>
                    <th class="srSS"><?php echo xlt('SS'); ?></th>
                    <th class="srDOB"><?php echo xlt('DOB'); ?></th>
                    <th class="srID"><?php echo xlt('ID'); ?></th>
                </tr>
                </thead>
                <tbody id="searchResults">
                <?php
                if (is_countable($result)) {
                    foreach ($result as $iter) {
                        $iterpid = $iter['pid'];
                        $iterlname = $iter['lname'];
                        $iterfname = $iter['fname'];
                        $itermname = $iter['mname'];
                        $iterdob = $iter['DOB'];
                        // If billing note exists, then it gets special coloring and an extra line of output
                        // in the 'name' column.
                        $trClass = "oneresult";
                        if (!empty($iter['billing_note'])) {
                            $trClass .= " billing";
                        }

                        echo " <tr class='" . $trClass . "' id='" .
                            attr($iterpid . "~" . $iterlname . "~" . $iterfname . "~" . $iterdob) . "'>";
                        echo "  <td class='srName'>" . text($iterlname . ", " . $iterfname . " " . $itermname);
                        if (!empty($iter['billing_note'])) {
                            echo "<br />" . text($iter['billing_note']);
                        }
                        echo "</td>\n";
                        echo "  <td class='srPhone'>" . text($iter['phone_home']) . "</td>\n";
                        echo "  <td class='srCellPhone'>" . text($iter['phone_cell']) . "</td>\n";
                        echo "  <td class='srEmail'>" . text($iter['email']) . "</td>\n";
                        echo "  <td class='srSS'>" . text($iter['ss']) . "</td>\n";
                        echo "  <td class='srDOB'>" . text($iter['DOB']) . "</td>\n";
                        echo "  <td class='srID'>" . text($iter['pubpid']) . "</td>\n";
                        echo " </tr>";
                    }
                }
                ?>
                </tbody>
            </table>

        <?php endif; ?>

        <script>

            // jQuery stuff to make the page a little easier to use

            $(function () {
                $("#searchparm").focus();
                $(".oneresult").mouseover(function () {
                    $(this).toggleClass("highlight");
                });
                $(".oneresult").mouseout(function () {
                    $(this).toggleClass("highlight");
                });
                $(".oneresult").click(function () {
                    SelectPatient(this);
                });
                //ViSolve
                $(".noresult").click(function () {
                    SubmitForm(this);
                });

                //$(".event").dblclick(function() { EditEvent(this); });
                $("#theform").submit(function () {
                    SubmitForm(this);
                });

                $('select[name="searchby"]').on('change', function () {
                    if ($(this).val() === 'DOB') {
                        $('#searchparm').datetimepicker({
                            <?php $datetimepicker_timepicker = false; ?>
                            <?php $datetimepicker_showseconds = false; ?>
                            <?php $datetimepicker_formatInput = true; ?>
                            <?php require(OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php'); ?>
                            <?php // can add any additional javascript settings to datetimepicker here; need to prepend first setting with a comma ?>
                        });
                    } else {
                        $('#searchparm').datetimepicker("destroy");
                    }
                });
            });

            function selpid(pid, lname, fname, dob) {
                if (opener.closed || !opener.setpatient)
                    alert(<?php echo xlj('The destination form was closed; I cannot act on your selection.'); ?>);
                else
                    opener.setpatient(pid, lname, fname, dob);
                dlgclose();
                return false;
            }

            // show the 'searching...' status and submit the form
            var SubmitForm = function (eObj) {
                $("#submitbtn").css("disabled", "true");
                $("#searchspinner").css("visibility", "visible");
                return true;
            }


            // another way to select a patient from the list of results
            // parts[] ==>  0=PID, 1=LName, 2=FName, 3=DOB
            var SelectPatient = function (eObj) {
                objID = eObj.id;
                var parts = objID.split("~");
                return selpid(parts[0], parts[1], parts[2], parts[3]);
            }

        </script>

    </div>
</body>
</html>
