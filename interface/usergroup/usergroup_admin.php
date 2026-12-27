<?php

/**
 * This script assigns ACL 'Emergency login'.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Roberto Vasquez <robertogagliotta@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Daniel Pflieger <daniel@mi-squared.com> <daniel@growlingflea.com>
 * @author    Ken Chapple <ken@mi-squared.com>
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Robert DOwn <robertdown@live.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2015 Roberto Vasquez <robertogagliotta@gmail.com>
 * @copyright Copyright (c) 2017-2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2021 Daniel Pflieger <daniel@mi-squared.com> <daniel@growlingflea.com>
 * @copyright Copyright (c) 2021 Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2021 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2022-2023 Robert Down <robertdown@live.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\SignedInUser;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputInt;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\User\UserCreatedEvent;
use OpenEMR\Events\User\UserUpdatedEvent;
use OpenEMR\Services\User\EditUserPasswordSave;
use OpenEMR\Services\UserService;
use OpenEMR\Services\UserTaxonomyService;
use OpenEMR\Services\Utils\DateFormatterUtils;
use Symfony\Component\HttpFoundation\Request;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$request = CurrentRequest::get();
if (!CsrfUtils::verifyFormRequest($request, $session)) {
    CsrfUtils::csrfNotVerified();
}

if (!AclMain::aclCheckCore('admin', 'users')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for admin/users: User / Groups", xl("User / Groups"));
}

if (!AclMain::aclCheckCore('admin', 'super')) {
    // block non-administrator user from create administrator
    if (!empty($_POST['access_group'])) {
        foreach ($_POST['access_group'] as $aro_group) {
            if (AclExtended::isGroupIncludeSuperuser($aro_group)) {
                die(xlt('Saving denied'));
            };
            // a user can only assign groups whose permissions they hold
            if (!is_string($aro_group) || !AclExtended::iHaveGroupPermissions($aro_group)) {
                die(xlt('Saving denied'));
            }
        }
    }
    if (($_POST['mode'] ?? '') === 'update') {
        // block non-administrator user from update administrator
        $user_service = new UserService();
        $user = $user_service->getUser($_POST['id']);
        $targetUsername = is_array($user) ? ($user['username'] ?? null) : null;
        if (!is_string($targetUsername) || $targetUsername === '') {
            AccessDeniedHelper::denyWithTemplate(
                'User-update POST rejected: target user id resolved no users row',
                xl('User / Groups')
            );
        }
        $aro_groups = AclExtended::aclGetGroupTitles($targetUsername);
        foreach ($aro_groups as $aro_group) {
            if (AclExtended::isGroupIncludeSuperuser($aro_group)) {
                die(xlt('Saving denied'));
            };
        }
        // Mirror the user-list rendering gate: `iHavePermissionsOf` is
        // the check the Users page already uses to decide whether to
        // show a given user to the current admin. Enforce the same gate
        // on the update boundary so a POST crafted against a user id
        // the attacker cannot see via the UI is rejected too.
        if (!AclExtended::iHavePermissionsOf($targetUsername)) {
            AccessDeniedHelper::denyWithTemplate(
                'User-update POST rejected: current user lacks iHavePermissionsOf for the target',
                xl('User / Groups')
            );
        }
    }
}

$alertmsg = '';
$taxonomyAlert = '';
$bg_msg = '';
$set_active_msg = 0;
$show_message = 0;

/* Sending a mail to the admin when the breakglass user is activated only if $GLOBALS['Emergency_Login_email'] is set to 1 */
if (!empty($_POST['access_group']) && is_array($_POST['access_group'])) {
    $bg_count = count($_POST['access_group']);
    $mail_id = explode(".", OEGlobalsBag::getInstance()->getString('SMTP_HOST'));
    for ($i = 0; $i < $bg_count; $i++) {
        if (($_POST['access_group'][$i] == "Emergency Login") && ($_POST['active'] == 'on') && ($_POST['pre_active'] == 0)) {
            if (($_POST['get_admin_id'] == 1) && ($_POST['admin_id'] != "")) {
                $res = sqlStatement("select username from users where id= ? ", [$_POST["id"]]);
                $row = sqlFetchArray($res);
                $uname = $row['username'];
                $mail = new MyMailer();
                $mail->From = OEGlobalsBag::getInstance()->getString("practice_return_email_path");
                $mail->FromName = "Administrator OpenEMR";
                $text_body = "Hello Security Admin,\n\n The Emergency Login user " . $uname .
                    " was activated at " . date('l jS \of F Y h:i:s A') . " \n\nThanks,\nAdmin OpenEMR.";
                $mail->Body = $text_body;
                $mail->Subject = "Emergency Login User Activated";
                $mail->AddAddress($_POST['admin_id']);
                $mail->Send();
            }
        }
    }
}

/* To refresh and save variables in mail frame */
if (isset($_POST["privatemode"]) && $_POST["privatemode"] == "user_admin") {
    if ($_POST["mode"] == "update") {
        // The username stays as it was created; the edit form shows it read-only.
        if ($_POST["taxid"]) {
            sqlStatement("update users set federaltaxid=? where id= ? ", [$_POST["taxid"], $_POST["id"]]);
        }

        if ($_POST["state_license_number"]) {
            sqlStatement("update users set state_license_number=? where id= ? ", [$_POST["state_license_number"], $_POST["id"]]);
        }

        if ($_POST["drugid"]) {
            sqlStatement("update users set federaldrugid=? where id= ? ", [$_POST["drugid"], $_POST["id"]]);
        }

        if ($_POST["upin"]) {
            sqlStatement("update users set upin=? where id= ? ", [$_POST["upin"], $_POST["id"]]);
        }

        if ($_POST["npi"]) {
            sqlStatement("update users set npi=? where id= ? ", [$_POST["npi"], $_POST["id"]]);
        }

        if ($_POST["taxonomy"]) {
            sqlStatement("update users set taxonomy = ? where id= ? ", [$_POST["taxonomy"], $_POST["id"]]);
        }

        // Additional taxonomies (a provider who practices in more than one specialty). The field is only posted
        // when the form rendered it, so a missing field leaves the stored list alone.
        $taxonomyPost = Request::createFromGlobals()->request;
        $extraTaxonomyField = $taxonomyPost->all()['taxonomy_extra'] ?? null;
        if (is_array($extraTaxonomyField)) {
            $invalidTaxonomies = (new UserTaxonomyService())->saveExtras($taxonomyPost->getInt('id'), $extraTaxonomyField);
            if ($invalidTaxonomies !== []) {
                $taxonomyAlert = xl('The additional taxonomy codes were not saved. These are not taxonomy codes:') . ' ' . implode(', ', $invalidTaxonomies) . '.';
            }
        }

        if ($_POST["lname"]) {
            sqlStatement("update users set lname=? where id= ? ", [$_POST["lname"], $_POST["id"]]);
        }

        if ($_POST["suffix"]) {
            sqlStatement("update users set suffix=? where id= ? ", [$_POST["suffix"], $_POST["id"]]);
        }

        if ($_POST["valedictory"]) {
            sqlStatement("update users set valedictory=? where id= ? ", [$_POST["valedictory"], $_POST["id"]]);
        }

        if ($_POST["job"]) {
            sqlStatement("update users set specialty=? where id= ? ", [$_POST["job"], $_POST["id"]]);
        }

        if ($_POST["mname"]) {
            sqlStatement("update users set mname=? where id= ? ", [$_POST["mname"], $_POST["id"]]);
        }

        if ($_POST["facility_id"]) {
            sqlStatement("update users set facility_id = ? where id = ? ", [$_POST["facility_id"], $_POST["id"]]);
            // (CHEMED) Update facility name when changing the id
            sqlStatement("UPDATE users, facility SET users.facility = facility.name WHERE facility.id = ? AND users.id = ?", [$_POST["facility_id"], $_POST["id"]]);
            // END (CHEMED)
        }

        if ($_POST["billing_facility_id"]) {
            sqlStatement("update users set billing_facility_id = ? where id = ? ", [$_POST["billing_facility_id"], $_POST["id"]]);
            // (CHEMED) Update facility name when changing the id
            sqlStatement("UPDATE users, facility SET users.billing_facility = facility.name WHERE facility.id = ? AND users.id = ?", [$_POST["billing_facility_id"], $_POST["id"]]);
            // END (CHEMED)
        }

        if (OEGlobalsBag::getInstance()->getBoolean('gbl_fac_warehouse_restrictions') || OEGlobalsBag::getInstance()->getBoolean('restrict_user_facility')) {
            if (empty($_POST["schedule_facility"])) {
                $_POST["schedule_facility"] = [];
            }
            $tmpres = sqlStatement(
                "SELECT * FROM users_facility WHERE " .
                "tablename = ? AND table_id = ?",
                ['users', $_POST["id"]]
            );
            // $olduf will become an array of entries to delete.
            $olduf = [];
            while ($tmprow = sqlFetchArray($tmpres)) {
                $olduf[$tmprow['facility_id'] . '/' . $tmprow['warehouse_id']] = true;
            }
            // Now process the selection of facilities and warehouses.
            foreach ($_POST["schedule_facility"] as $tqvar) {
                if (($i = strpos((string) $tqvar, '/')) !== false) {
                    $facid = substr((string) $tqvar, 0, $i);
                    $whid = substr((string) $tqvar, $i + 1);
                    // If there was also a facility-only selection for this warehouse then remove it.
                    if (isset($olduf["$facid/"])) {
                        $olduf["$facid/"] = true;
                    }
                } else {
                    $facid = $tqvar;
                    $whid = '';
                }
                if (!isset($olduf["$facid/$whid"])) {
                    sqlStatement(
                        "INSERT INTO users_facility SET tablename = ?, table_id = ?, " .
                        "facility_id = ?, warehouse_id = ?",
                        ['users', $_POST["id"], $facid, $whid]
                    );
                }
                $olduf["$facid/$whid"] = false;
            }
            // Now delete whatever is left over for this user.
            foreach ($olduf as $key => $value) {
                if ($value && ($i = strpos($key, '/')) !== false) {
                    $facid = substr($key, 0, $i);
                    $whid = substr($key, $i + 1);
                    sqlStatement(
                        "DELETE FROM users_facility WHERE " .
                        "tablename = ? AND table_id = ? AND facility_id = ? AND warehouse_id = ?",
                        ['users', $_POST["id"], $facid, $whid]
                        // At one time binding here screwed up by matching all warehouse_id values
                        // when it's an empty string, and so the code below was used.
                        /**********************************************
                        "tablename = 'users' AND table_id = '" . add_escape_custom($_POST["id"]) . "'" .
                        " AND facility_id = '" . add_escape_custom($facid) . "'" .
                        " AND warehouse_id = '" . add_escape_custom($whid) . "'"
                        **********************************************/
                    );
                }
            }
        }

        if ($_POST["fname"]) {
            sqlStatement("update users set fname=? where id= ? ", [$_POST["fname"], $_POST["id"]]);
        }

        if (isset($_POST['default_warehouse'])) {
            sqlStatement("UPDATE users SET default_warehouse = ? WHERE id = ?", [$_POST['default_warehouse'], $_POST["id"]]);
        }

        if (isset($_POST['irnpool'])) {
            sqlStatement("UPDATE users SET irnpool = ? WHERE id = ?", [$_POST['irnpool'], $_POST["id"]]);
        }

        if (!empty($_POST['clear_2fa'])) {
            sqlStatement("DELETE FROM login_mfa_registrations WHERE user_id = ?", [$_POST['id']]);
        }

        $passwordError = EditUserPasswordSave::save(CurrentRequest::get()->request, SignedInUser::id($session), new AuthUtils());
        if ($passwordError !== null) {
            error_log(errorLogEscape($passwordError));
            $alertmsg .= $passwordError;
        }

        $tqvar  = (!empty($_POST["authorized"])) ? 1 : 0;
        $actvar = (!empty($_POST["active"]))     ? 1 : 0;
        $calvar = (!empty($_POST["calendar"]))   ? 1 : 0;
        $portalvar = (!empty($_POST["portal_user"])) ? 1 : 0;

        sqlStatement("UPDATE users SET authorized = ?, active = ?, " .
        "calendar = ?, portal_user = ?, see_auth = ? WHERE " .
        "id = ? ", [$tqvar, $actvar, $calvar, $portalvar, $_POST['see_auth'], $_POST["id"]]);
        // Deactivation terminates the browser session (authCheckSession
        // requires users.active = 1) but the OAuth refresh-token path
        // does not consult users.active, so a refresh token issued
        // before this moment would keep minting access tokens until its
        // own expiry (up to three months). Mirror the password-change
        // revocation block: whenever the saved state is inactive, mark
        // every outstanding api_refresh_token / api_token for this user
        // as revoked so the API side of the account is closed at the
        // same moment the browser side is.
        //
        // Keyed on the saved state alone rather than the pre_active→
        // active delta so two concurrent admin sessions can't race the
        // revoke: if admin A opens the form while the user is inactive
        // (pre_active=0), admin B activates and saves (users.active=1,
        // tokens issued), then admin A saves with the stale pre_active=0
        // and active=0, a delta check would skip the revoke and leave
        // B's newly-issued tokens live. The UPDATEs are idempotent
        // (`WHERE revoked = 0`) so repeated saves are cheap.
        if ($actvar === 0) {
            AuthUtils::revokeOAuthTokensForUser(
                CurrentRequest::get()->request->getInt('id')
            );
        }
        // Display message when Emergency Login user was activated
        if (is_countable($_POST['access_group'])) {
            $bg_count = count($_POST['access_group']);
            for ($i = 0; $i < $bg_count; $i++) {
                if (($_POST['access_group'][$i] == "Emergency Login") && ($_POST['pre_active'] == 0) && ($actvar === 1)) {
                    $show_message = 1;
                }
            }

            if (($_POST['access_group'])) {
                for ($i = 0; $i < $bg_count; $i++) {
                    if (($_POST['access_group'][$i] == "Emergency Login") && ($_POST['user_type']) == "" && ($_POST['check_acl'] == 1) && ($_POST['active']) != "") {
                        $set_active_msg = 1;
                    }
                }
            }
        }

        if (isset($_POST["comments"])) {
            sqlStatement("update users set info = ? where id = ? ", [$_POST["comments"], $_POST["id"]]);
        }

        $erxrole = $_POST['erxrole'] ?? '';
        sqlStatement("update users set newcrop_user_role = ? where id = ? ", [$erxrole, $_POST["id"]]);

        if (isset($_POST["physician_type"])) {
            sqlStatement("update users set physician_type = ? where id = ? ", [$_POST["physician_type"], $_POST["id"]]);
        }

        $roleRequest = CurrentRequest::get()->request;
        if ($roleRequest->has('main_menu_role') || $roleRequest->has('patient_menu_role')) {
            $roleUserId = $roleRequest->get('id');
            $actor = $session->get('authUser');
            $provider = $session->get('authProvider');
            $actorName = is_string($actor) ? $actor : '';
            $providerName = is_string($provider) ? $provider : '';
            $roleEvents = \OpenEMR\Common\Database\QueryUtils::inTransaction(
                static function () use ($roleRequest, $roleUserId): array {
                    $roleRow = \OpenEMR\Common\Database\QueryUtils::querySingleRow(
                        "SELECT username, main_menu_role, patient_menu_role FROM users WHERE id = ? FOR UPDATE",
                        [$roleUserId],
                        false,
                    );
                    if (!is_array($roleRow)) {
                        return [];
                    }
                    $username = $roleRow['username'] ?? null;
                    $main = $roleRow['main_menu_role'] ?? null;
                    $patient = $roleRow['patient_menu_role'] ?? null;
                    $roleUser = is_string($username) ? $username : '';
                    if (is_int($roleUserId) || (is_string($roleUserId) && ctype_digit($roleUserId))) {
                        $roleId = (string) $roleUserId;
                        $roleUser = $roleUser === '' ? $roleId : $roleUser . ' (' . $roleId . ')';
                    }
                    $oldMain = is_string($main) ? $main : '';
                    $oldPatient = is_string($patient) ? $patient : '';
                    $pending = [];
                    if ($roleRequest->has('main_menu_role')) {
                        $postedMain = InputString::of($roleRequest, 'main_menu_role');
                        if (is_string($postedMain)) {
                            $mainMenuRole = \OpenEMR\Common\Auth\MenuRoleAudit::stored($postedMain);
                            $roleComment = \OpenEMR\Common\Auth\MenuRoleAudit::comment(
                                'Main menu role',
                                $roleUser,
                                $oldMain,
                                $mainMenuRole
                            );
                            if ($roleComment !== null) {
                                \OpenEMR\Common\Database\QueryUtils::sqlStatementThrowException(
                                    "update `users` set `main_menu_role` = ? where `id` = ? ",
                                    [$mainMenuRole, $roleUserId],
                                    true,
                                );
                                $pending[] = $roleComment;
                            }
                        }
                    }
                    if ($roleRequest->has('patient_menu_role')) {
                        $postedPatient = InputString::of($roleRequest, 'patient_menu_role');
                        if (is_string($postedPatient)) {
                            $patientMenuRole = \OpenEMR\Common\Auth\MenuRoleAudit::stored($postedPatient);
                            $roleComment = \OpenEMR\Common\Auth\MenuRoleAudit::comment(
                                'Patient menu role',
                                $roleUser,
                                $oldPatient,
                                $patientMenuRole
                            );
                            if ($roleComment !== null) {
                                \OpenEMR\Common\Database\QueryUtils::sqlStatementThrowException(
                                    "update `users` set `patient_menu_role` = ? where `id` = ? ",
                                    [$patientMenuRole, $roleUserId],
                                    true,
                                );
                                $pending[] = $roleComment;
                            }
                        }
                    }

                    return $pending;
                }
            );
            $roleLogger = \OpenEMR\Common\Logging\EventAuditLogger::getInstance();
            $logRoleAuditFailure = static function (\Doctrine\DBAL\Exception $failure, ?string $comment) use ($actorName, $providerName): void {
                \OpenEMR\BC\ServiceContainer::getLogger()->error('Menu role audit was not saved', [
                    'event' => 'security-administration-update',
                    'user' => $actorName,
                    'groupname' => $providerName,
                    'success' => 1,
                    'comment' => $comment,
                    'exception' => $failure,
                ]);
            };
            $recordRole = false;
            if ($roleEvents !== []) {
                try {
                    $recordRole = $roleLogger->recordsSecurityAdministration($actorName);
                } catch (\Doctrine\DBAL\Exception $roleAuditFailure) {
                    $saved = [];
                    foreach ($roleEvents as $roleComment) {
                        if (is_string($roleComment)) {
                            $saved[] = $roleComment;
                        }
                    }
                    $logRoleAuditFailure($roleAuditFailure, implode("\n", $saved));
                }
            }
            if ($recordRole) {
                foreach ($roleEvents as $roleComment) {
                    try {
                        $roleLogger->newEvent(
                            'security-administration-update',
                            $actorName,
                            $providerName,
                            1,
                            $roleComment
                        );
                    } catch (\Doctrine\DBAL\Exception $roleAuditFailure) {
                        $logRoleAuditFailure($roleAuditFailure, $roleComment);
                    }
                }
            }
        }
        if (isset($_POST["erxprid"])) {
            sqlStatement("update users set weno_prov_id = ? where id = ? ", [$_POST["erxprid"], $_POST["id"]]);
        }

        if (isset($_POST["supervisor_id"])) {
            sqlStatement("update users set supervisor_id = ? where id = ? ", [(int)$_POST["supervisor_id"], $_POST["id"]]);
        }
        if (isset($_POST["google_signin_email"])) {
            $googleSigninEmail = empty($_POST["google_signin_email"]) ? null : $_POST["google_signin_email"];
            sqlStatement("update users set google_signin_email = ? where id = ? ", [$googleSigninEmail, $_POST["id"]]);
        }

        if (isset($_POST["email"])) {
            $email = trim($_POST["email"]);
            sqlStatement("update users set email = ? where id = ? ", [$email, $_POST["id"]]);
        }

        // Set the access control group of user
        $user_data = sqlFetchArray(sqlStatement("select username from users where id= ?", [$_POST["id"]]));
        AclExtended::setUserAro(
            $_POST['access_group'],
            $user_data["username"],
            ($_POST['fname'] ?? ''),
            ($_POST['mname'] ?? ''),
            ($_POST['lname'] ?? '')
        );

        // TODO: why are we sending $user_data here when its overwritten with just the 'username' of the user updated
        // instead of the entire user data?  This makes the pre event data not very useful w/o doing a database hit...
        // Keep both passwords out of the event.
        $userUpdatedEvent = new UserUpdatedEvent($user_data, array_diff_key($_POST, ['adminPass' => true, 'clearPass' => true]));
        OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch($userUpdatedEvent, UserUpdatedEvent::EVENT_HANDLE);
    }
}

/* To refresh and save variables in mail frame  - Arb */
if (isset($_POST["mode"])) {
    if ($_POST["mode"] == "new_user") {
        if (empty($_POST["authorized"]) || $_POST["authorized"] != "1") {
            $_POST["authorized"] = 0;
        }

        $success = false;
        $calvar = (!empty($_POST["calendar"])) ? 1 : 0;
        $portalvar = (!empty($_POST["portal_user"])) ? 1 : 0;

        $res = sqlQuery("select username from users where username = ?", [trim((string) $_POST['rumple'])]);
        $doit = true;
        if (!empty($res['username'])) {
            $doit = false;
        }

        if ($doit) {
            // Declare field mappings by type: POST key => column name
            $stringFields = [
                'rumple'               => 'username',
                'fname'                => 'fname',
                'mname'                => 'mname',
                'lname'                => 'lname',
                'suffix'               => 'suffix',
                'email'                => 'email',
                'valedictory'          => 'valedictory',
                'federaltaxid'         => 'federaltaxid',
                'state_license_number' => 'state_license_number',
                'erxrole'              => 'newcrop_user_role',
                'physician_type'       => 'physician_type',
                'main_menu_role'       => 'main_menu_role',
                'patient_menu_role'    => 'patient_menu_role',
                'erxprid'              => 'weno_prov_id',
                'info'                 => 'info',
                'federaldrugid'        => 'federaldrugid',
                'upin'                 => 'upin',
                'npi'                  => 'npi',
                'taxonomy'             => 'taxonomy',
                'specialty'            => 'specialty',
                'default_warehouse'    => 'default_warehouse',
                'irnpool'              => 'irnpool',
            ];
            // POST key => [column name, default value]
            $intFields = [
                'authorized'           => ['authorized', 0],
                'facility_id'          => ['facility_id', 0],
                'billing_facility_id'  => ['billing_facility_id', 0],
                'see_auth'             => ['see_auth', 1],
                'supervisor_id'        => ['supervisor_id', 0],
            ];

            $post = CurrentRequest::get()->request;

            $userData = ['password' => 'NoLongerUsed'];
            foreach ($stringFields as $postKey => $column) {
                $userData[$column] = trim(InputString::of($post, $postKey) ?? '');
            }
            foreach ($intFields as $postKey => [$column, $default]) {
                // A present but non-integer value saves as 0, as filter_input_array() did.
                $userData[$column] = $post->has($postKey) ? (InputInt::of($post, $postKey) ?? 0) : $default;
            }

            // google_signin_email has a unique key constraint — store NULL for empty
            $googleSigninEmail = trim(InputString::of($post, 'google_signin_email') ?? '');
            $userData['google_signin_email'] = $googleSigninEmail !== '' ? $googleSigninEmail : null;

            // Precomputed integer fields
            $userData['calendar'] = $calvar;
            $userData['portal_user'] = $portalvar;

            $newUsername = $userData['username'];
            $authUtilsNewPassword = new AuthUtils();
            $success = $authUtilsNewPassword->updatePassword(
                $session->get('authUserID'),
                0,
                $_POST['adminPass'],
                $_POST['stiltskin'],
                true,
                $userData,
                $newUsername
            );
            if (!empty($authUtilsNewPassword->getErrorMessage())) {
                $alertmsg .= $authUtilsNewPassword->getErrorMessage();
            }
            if ($success) {
                // generate our uuid
                $uuid = UuidRegistry::getRegistryForTable('users')->createUuid();
                // set the facility name from the selected facility_id
                sqlStatement(
                    "UPDATE users, facility SET users.facility = facility.name, users.uuid =? WHERE facility.id = ? AND users.username = ?",
                    [
                        $uuid,
                        trim(($_POST['facility_id'] ?? '')),
                        trim(($_POST['rumple'] ?? ''))
                    ]
                );

                // set the billing facility name from the selected billing_facility_id
                sqlStatement(
                    "UPDATE users, facility SET users.billing_facility = facility.name, users.uuid =? WHERE facility.id = ? AND users.username = ?",
                    [
                        $uuid,
                        trim(($_POST['billing_facility_id'] ?? '')),
                        trim(($_POST['rumple'] ?? ''))
                    ]
                );

                sqlStatement(
                    "insert into `groups` set name = ?, user = ?",
                    [
                        trim(($_POST['groupname'] ?? '')),
                        trim(($_POST['rumple'] ?? ''))
                    ]
                );

                if (trim(($_POST['rumple'] ?? ''))) {
                              // Set the access control group of user
                              AclExtended::setUserAro(
                                  $_POST['access_group'],
                                  trim(($_POST['rumple'] ?? '')),
                                  trim(($_POST['fname'] ?? '')),
                                  trim(($_POST['mname'] ?? '')),
                                  trim(($_POST['lname'] ?? ''))
                              );
                }
            }
        } else {
            $alertmsg .= xl('User') . ' ' . trim(($_POST['rumple'] ?? '')) . ' ' . xl('already exists.');
        }

        if ($_POST['access_group']) {
            $bg_count = count($_POST['access_group']);
            for ($i = 0; $i < $bg_count; $i++) {
                if ($_POST['access_group'][$i] == "Emergency Login") {
                      $set_active_msg = 1;
                }
            }
        }

        // this event should only fire if we actually succeeded in creating the user...
        if ($success) {
            // let's make sure we send on our uuid alongside the id of the user
            $submittedData = $_POST;
            $submittedData['uuid'] = $uuid ?? null;
            $submittedData['username'] = $submittedData['rumple'] ?? null;
            $userCreatedEvent = new UserCreatedEvent($submittedData);
            unset($submittedData); // clear things out in case we have any sensitive data here
            OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch($userCreatedEvent, UserCreatedEvent::EVENT_HANDLE);
        }
    } elseif ($_POST["mode"] == "new_group") {
        $res = sqlStatement("select distinct name, user from `groups`");
        $result = [];
        for ($iter = 0; $row = sqlFetchArray($res); $iter++) {
            $result[$iter] = $row;
        }

        $doit = 1;
        foreach ($result as $iter) {
            if ($doit === 1 && $iter["name"] == (trim(($_POST['groupname'] ?? ''))) && $iter["user"] == (trim(($_POST['rumple'] ?? '')))) {
                $doit--;
            }
        }

        if ($doit === 1) {
            sqlStatement(
                "insert into `groups` set name = ?, user = ?",
                [
                    trim(($_POST['groupname'] ?? '')),
                    trim(($_POST['rumple'] ?? ''))
                ]
            );
        } else {
            $alertmsg .= "User " . trim(($_POST['rumple'] ?? '')) .
            " is already a member of group " . trim(($_POST['groupname'] ?? '')) . ". ";
        }
    }
}

if (isset($_GET["mode"])) {
  /*******************************************************************
  // This is the code to delete a user.  Note that the link which invokes
  // this is commented out.  Somebody must have figured it was too dangerous.
  //
  if ($_GET["mode"] == "delete") {
    $res = sqlStatement("select distinct username, id from users where id = '" .
      $_GET["id"] . "'");
    for ($iter = 0; $row = sqlFetchArray($res); $iter++)
      $result[$iter] = $row;

    // TBD: Before deleting the user, we should check all tables that
    // reference users to make sure this user is not referenced!

    foreach($result as $iter) {
      sqlStatement("delete from `groups` where user = '" . $iter["username"] . "'");
    }
    sqlStatement("delete from users where id = '" . $_GET["id"] . "'");
  }
  *******************************************************************/

    if ($_GET["mode"] == "delete_group") {
        $res = sqlStatement("select distinct user from `groups` where id = ?", [$_GET["id"]]);
        $result = [];
        for ($iter = 0; $row = sqlFetchArray($res); $iter++) {
            $result[$iter] = $row;
        }

        $un = '';
        foreach ($result as $iter) {
            $un = $iter["user"];
        }

        $res = sqlStatement("select name, user from `groups` where user = ? " .
        "and id != ?", [$un, $_GET["id"]]);

        // Remove the user only if they are also in some other group.  I.e. every
        // user must be a member of at least one group.
        if (sqlFetchArray($res) != false) {
              sqlStatement("delete from `groups` where id = ?", [$_GET["id"]]);
        } else {
              $alertmsg .= "You must add this user to some other group before " .
                "removing them from this group. ";
        }
    }
}
// AJAX form submits from usergroup_admin_add and user_admin.php
// return the alert message (empty on success) and stop rendering the page
if ($request->query->has('mode') || $request->request->has('mode')) {
    echo text(trim($alertmsg . ' ' . $taxonomyAlert));
    return;
}

$form_inactive = !empty($_POST['form_inactive']);

?>
<html>
<head>
<title><?php echo xlt('User / Groups');?></title>

<?php Header::setupHeader(['common', 'usergroup-admin-dialogs']); ?>

<script>

$(function () {

    tabbify();

});

function authorized_clicked() {
 var f = document.forms[0];
 f.calendar.disabled = !f.authorized.checked;
 f.calendar.checked  =  f.authorized.checked;
}

function resetCounter(username) {
    top.restoreSession();
    request = new FormData;
    request.append("function", "resetUsernameCounter");
    request.append("username", username);
    request.append("csrf_token_form", <?php echo js_escape(CsrfUtils::collectCsrfToken($session, 'counter')); ?>);
    fetch("<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/library/ajax/login_counter_ip_tracker.php", {
        method: 'POST',
        credentials: 'same-origin',
        body: request
    });
    let loginCounterElement = document.getElementById('login-counter-' + username);
    loginCounterElement.innerHTML = "0";
}

function resetMfaCounter(username) {
    top.restoreSession();
    request = new FormData;
    request.append("function", "resetMfaFailCounter");
    request.append("username", username);
    request.append("csrf_token_form", <?php echo js_escape(CsrfUtils::collectCsrfToken($session, 'counter')); ?>);
    fetch("<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/library/ajax/login_counter_ip_tracker.php", {
        method: 'POST',
        credentials: 'same-origin',
        body: request
    }).then(function (response) {
        // Only paint "cleared" once the server confirmed success: the
        // resetMfaFailCounter handler returns 403 on ACL denial. Network
        // errors reject the promise and are handled by the .catch below;
        // fetch does not resolve with response.ok=false in that case.
        // The pre-existing resetCounter above still updates optimistically
        // since it shares the whole-file legacy pattern.
        if (!response.ok) {
            return;
        }
        let mfaCounterElement = document.getElementById('mfa-counter-' + username);
        mfaCounterElement.innerHTML = "0";
    }).catch(function () {
        // Leave the displayed counter unchanged on network errors.
    });
}

</script>

</head>
<body class="body_top">

<div class="container">
    <div class="row">
        <div class="col-12">
            <div class="page-title">
                <h2><?php echo xlt('User / Groups');?></h2>
            </div>
        </div>
    </div>
    <div class="row">
        <div class="col-12">
            <div class="btn-group">
                <a href="usergroup_admin_add.php" class="medium_modal btn btn-secondary btn-add"><?php echo xlt('Add User'); ?></a>
                <a href="facility_user.php" class="btn btn-secondary btn-show"><?php echo xlt('View Facility Specific User Information'); ?></a>
            </div>
            <form name='userlist' method='post' style="display: inline;" class="form-inline" class="float-right" action='usergroup_admin.php' onsubmit='return top.restoreSession()'>
                <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
                <div class="checkbox">
                    <label for="form_inactive">
                        <input type='checkbox' class="form-control" id="form_inactive" name='form_inactive' value='1' onclick='submit()' <?php echo ($form_inactive) ? 'checked ' : ''; ?>>
                        <?php echo xlt('Include inactive users'); ?>
                    </label>
                </div>
            </form>
        </div>
    </div>
    <div class="row">
        <div class="col-12">
            <?php
            if ($set_active_msg === 1) {
                echo "<div class='alert alert-danger'>" . xlt('Emergency Login ACL is chosen. The user is still in active state, please de-activate the user and activate the same when required during emergency situations. Visit Administration->Users for activation or de-activation.') . "</div><br />";
            }

            if ($show_message === 1) {
                echo "<div class='alert alert-danger'>" . xlt('The following Emergency Login User is activated:') . " " . "<b>" . text($_GET['fname']) . "</b>" . "</div><br />";
                echo "<div class='alert alert-danger'>" . xlt('Emergency Login activation email will be circulated only if following settings in the interface/globals.php file are configured:') . " \$GLOBALS['Emergency_Login_email'], \$GLOBALS['Emergency_Login_email_id']</div>";
            }

            ?>
            <div class="table-responsive">
                <table class="table table-striped table-sm">
                    <thead>
                        <tr>
                            <th><?php echo xlt('Username'); ?></th>
                            <th><?php echo xlt('Real Name'); ?></th>
                            <th><?php echo xlt('Email'); ?></th>
                            <th><?php echo xlt('Additional Info'); ?></th>
                            <th><?php echo xlt('Authorized'); ?></th>
                            <th><?php echo xlt('MFA'); ?></th>
                            <?php
                            $checkPassExp = false;
                            if ((OEGlobalsBag::getInstance()->getInt('password_expiration_days') != 0) && (check_integer(OEGlobalsBag::getInstance()->getInt('password_expiration_days'))) && (check_integer(OEGlobalsBag::getInstance()->getInt('password_grace_time')))) {
                                $checkPassExp = true;
                                echo '<th>' . xlt('Password Expiration') . '</th>';
                            }
                            ?>
                            <th><?php echo xlt('Failed Login Counter'); ?></th>
                            <th><?php echo xlt('MFA Fail Counter'); ?></th>
                        </tr>
                    <tbody>
                        <?php
                        $query = "SELECT * FROM users WHERE username != '' ";
                        if (!$form_inactive) {
                            $query .= "AND active = '1' ";
                        }

                        $query .= "ORDER BY username";
                        $res = sqlStatement($query);
                        $result4 = [];
                        for ($iter = 0; $row = sqlFetchArray($res); $iter++) {
                            $result4[$iter] = $row;
                        }

                        $current_date = '';
                        $pwd_expires = '';
                        $grace_time = '';
                        foreach ($result4 as $iter) {
                            // Skip this user if logged-in user does not have all of its permissions.
                            // Note that a superuser now has all permissions.
                            if (!AclExtended::iHavePermissionsOf($iter['username'])) {
                                continue;
                            }

                            $iter["authorized"] = $iter["authorized"] ? xl('yes') : xl('no');

                            $mfa = sqlQuery(
                                "SELECT `method` FROM `login_mfa_registrations` " .
                                "WHERE `user_id` = ? AND (`method` = 'TOTP' OR `method` = 'U2F')",
                                [$iter['id']]
                            );
                            $isMfa = !empty($mfa['method']) ? xl('yes') : xl('no');

                            $hasSecureRow = false;
                            if ($checkPassExp && !empty($iter["active"])) {
                                $current_date = date("Y-m-d");
                                $userSecure = QueryUtils::querySingleRow("SELECT `last_update_password` FROM `users_secure` WHERE `id` = ?", [$iter['id']], log: false);
                                if (is_array($userSecure)) {
                                    $hasSecureRow = true;
                                    $pwd_expires = date("Y-m-d", strtotime($userSecure['last_update_password'] . "+" . OEGlobalsBag::getInstance()->getInt('password_expiration_days') . " days"));
                                    $grace_time = date("Y-m-d", strtotime($pwd_expires . "+" . OEGlobalsBag::getInstance()->getInt('password_grace_time') . " days"));
                                }
                            }

                            print "<tr>
                                <td><a href='user_admin.php?" . QueryString::buildUntyped(['id' => $iter["id"], 'csrf_token_form' => CsrfUtils::collectCsrfToken(session: $session)]) .
                                "' class='medium_modal' onclick='top.restoreSession()'>" . text($iter["username"]) . "</a>" . "</td>
                                <td>" . text($iter["fname"]) . ' ' . text($iter["lname"]) . "&nbsp;</td>
                                <td>" . text($iter["email"] ?? '') . "&nbsp;</td>
                                <td>" . text($iter["info"]) . "&nbsp;</td>
                                <td align='left'><span>" . text($iter["authorized"]) . "</td>
                                <td align='left'><span>" . text($isMfa) . "</td>";
                            if ($checkPassExp) {
                                if (AuthUtils::useActiveDirectory($iter["username"]) || empty($iter["active"]) || !$hasSecureRow) {
                                    // LDAP and credential-free users bypass the expired password mechanism
                                    echo '<td>';
                                    echo xlt('Not Applicable');
                                } elseif (strtotime($current_date) > strtotime($grace_time)) {
                                    echo '<td class="bg-danger text-light">';
                                    echo xlt('Expired');
                                } elseif (strtotime($current_date) > strtotime($pwd_expires)) {
                                    echo '<td class="bg-warning text-dark">';
                                    echo xlt('Grace Period');
                                } else {
                                    echo '<td>';
                                    echo text(oeFormatShortDate($pwd_expires));
                                }
                                echo '</td>';
                            }
                            if (empty($iter["active"])) {
                                echo '<td>';
                                echo xlt('Not Applicable');
                                echo '</td>';
                                echo '<td>';
                                echo xlt('Not Applicable');
                                echo '</td>';
                            } else {
                                echo '<td id="login-counter-' . attr($iter["username"]) .  '">';
                                $queryCounter = QueryUtils::querySingleRow("SELECT `login_fail_counter`, `last_login_fail`, `mfa_fail_counter`, `mfa_last_fail`, TIMESTAMPDIFF(SECOND, `last_login_fail`, NOW()) as `seconds_last_login_fail`, TIMESTAMPDIFF(SECOND, `mfa_last_fail`, NOW()) as `seconds_mfa_last_fail` FROM `users_secure` WHERE BINARY `username` = ?", [$iter["username"]], log: false);
                                if (!empty($queryCounter['login_fail_counter'])) {
                                    echo text($queryCounter['login_fail_counter']);
                                    if (!empty($queryCounter['last_login_fail'])) {
                                        echo ' (' . xlt('last on') . ' ' . text(DateFormatterUtils::oeFormatDateTime($queryCounter['last_login_fail'])) . ')';
                                    }
                                    echo ' ' . '<button type="button" class="btn btn-sm btn-danger ml-1" onclick="resetCounter(' . attr_js($iter["username"]) . ')">' . xlt("Reset Counter") . '</button>';
                                    $autoBlocked = false;
                                    $autoBlockEnd = null;
                                    if (OEGlobalsBag::getInstance()->getInt('password_max_failed_logins') != 0 && ($queryCounter['login_fail_counter'] > OEGlobalsBag::getInstance()->getInt('password_max_failed_logins'))) {
                                        if (OEGlobalsBag::getInstance()->getInt('time_reset_password_max_failed_logins') != 0) {
                                            if ($queryCounter['seconds_last_login_fail'] < OEGlobalsBag::getInstance()->getInt('time_reset_password_max_failed_logins')) {
                                                $autoBlocked = true;
                                                $autoBlockEnd = date('Y-m-d H:i:s', (time() + (OEGlobalsBag::getInstance()->getInt('time_reset_password_max_failed_logins') - $queryCounter['seconds_last_login_fail'])));
                                            }
                                        } else {
                                            $autoBlocked = true;
                                        }
                                    }
                                    if ($autoBlocked) {
                                        echo '<br>' . xlt("Currently Autoblocked");
                                        if (!empty($autoBlockEnd)) {
                                            echo ' (' . xlt("Autoblock ends on") . ' ' . text(DateFormatterUtils::oeFormatDateTime($autoBlockEnd)) . ')';
                                        }
                                    }
                                } else {
                                    echo '0';
                                }
                                echo '</td>';
                                // Narrow the mixed row values coming out of the query into typed locals
                                // so the new MFA column doesn't grow the phpstan baseline for this
                                // legacy renderer.
                                $mfaCounter = is_numeric($queryCounter['mfa_fail_counter'] ?? null)
                                    ? (int) $queryCounter['mfa_fail_counter']
                                    : 0;
                                $mfaLastFail = is_string($queryCounter['mfa_last_fail'] ?? null)
                                    ? $queryCounter['mfa_last_fail']
                                    : '';
                                $mfaSeconds = is_numeric($queryCounter['seconds_mfa_last_fail'] ?? null)
                                    ? (int) $queryCounter['seconds_mfa_last_fail']
                                    : 0;
                                $iterUsername = is_string($iter["username"] ?? null) ? $iter["username"] : '';
                                echo '<td id="mfa-counter-' . attr($iterUsername) . '">';
                                if ($mfaCounter > 0) {
                                    echo text((string) $mfaCounter);
                                    if ($mfaLastFail !== '') {
                                        echo ' (' . xlt('last on') . ' ' . text(DateFormatterUtils::oeFormatDateTime($mfaLastFail)) . ')';
                                    }
                                    echo ' ' . '<button type="button" class="btn btn-sm btn-danger ml-1" onclick="resetMfaCounter(' . attr_js($iterUsername) . ')">' . xlt("Reset Counter") . '</button>';
                                    // MFA lockout mirrors the password lockout thresholds
                                    // (password_max_failed_logins + time_reset_password_max_failed_logins).
                                    // The gate in AuthUtils::isMfaChallengeBlocked() uses `>=` on the
                                    // counter and only expires the block when elapsed seconds are strictly
                                    // greater than the window — match both boundaries here so this display
                                    // doesn't disagree at counter == max or at seconds == window. The
                                    // password display above intentionally keeps `<` on the seconds
                                    // comparison to preserve pre-existing behaviour.
                                    $mfaAutoBlocked = false;
                                    $mfaAutoBlockEnd = null;
                                    $passwordMaxFailed = OEGlobalsBag::getInstance()->getInt('password_max_failed_logins');
                                    $passwordResetWindow = OEGlobalsBag::getInstance()->getInt('time_reset_password_max_failed_logins');
                                    if ($passwordMaxFailed !== 0 && $mfaCounter >= $passwordMaxFailed) {
                                        if ($passwordResetWindow !== 0) {
                                            if ($mfaSeconds <= $passwordResetWindow) {
                                                $mfaAutoBlocked = true;
                                                $mfaAutoBlockEnd = date('Y-m-d H:i:s', time() + ($passwordResetWindow - $mfaSeconds));
                                            }
                                        } else {
                                            $mfaAutoBlocked = true;
                                        }
                                    }
                                    if ($mfaAutoBlocked) {
                                        echo '<br>' . xlt("Currently Autoblocked");
                                        if ($mfaAutoBlockEnd !== null) {
                                            echo ' (' . xlt("Autoblock ends on") . ' ' . text(DateFormatterUtils::oeFormatDateTime($mfaAutoBlockEnd)) . ')';
                                        }
                                    }
                                } else {
                                    echo '0';
                                }
                                echo '</td>';
                            }
                            print "</tr>\n";
                        }
                        ?>
                    </tbody>
                </table>
            </div>
            <?php
            if (!OEGlobalsBag::getInstance()->getBoolean('disable_non_default_groups')) {
                $res = sqlStatement("select * from `groups` order by name");
                $result5 = [];
                for ($iter = 0; $row = sqlFetchArray($res); $iter++) {
                    $result5[$iter] = $row;
                }

                $grouplist = [];
                foreach ($result5 as $iter) {
                    $grouplist[$iter["name"]] = ($grouplist[$iter["name"]] ?? '') . text($iter["user"]) . "(<a class='link_submit' href='usergroup_admin.php?" . QueryString::buildUntyped(['mode' => 'delete_group', 'id' => $iter["id"], 'csrf_token_form' => CsrfUtils::collectCsrfToken(session: $session)]) . "' onclick='top.restoreSession()'>" . xlt('Remove') . "</a>), ";
                }

                foreach ($grouplist as $groupname => $list) {
                    print "<span class='bold'>" . text($groupname) . "</span><br />\n<span>" .
                        substr($list, 0, strlen($list) - 2) . "</span><br />\n";
                }
            }
            ?>
        </div>
    </div>
</div>
<script>
<?php
if ($alertmsg = trim($alertmsg . ' ' . $taxonomyAlert)) {
    echo "alert(" . js_escape($alertmsg) . ");\n";
}
?>
</script>
</body>
</html>
