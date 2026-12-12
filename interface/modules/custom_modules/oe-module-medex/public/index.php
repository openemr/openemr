<?php

/**
 * MedEx Onboarding page.
 *
 * Connects this OpenEMR to a MedEx account (or reuses the connection an earlier OpenEMR release
 * saved), sends the provider and facility directory, shows MedEx's hosted onboarding (the
 * agreements, providers and payment), then installs the full MedEx module
 * when MedEx releases it to the practice.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/globals.php';

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Auth\AuthHash;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Modules\MedExOnboarding\Client;
use OpenEMR\Modules\MedExOnboarding\Credentials;
use OpenEMR\Modules\MedExOnboarding\Installer;
use OpenEMR\Modules\MedExOnboarding\PracticeProfile;
use OpenEMR\Modules\MedExOnboarding\RosterSync;
use OpenEMR\Services\VersionService;

if (!AclMain::aclCheckCore('admin', 'super')) {
    echo xlt('Access denied');
    exit;
}

$request = CurrentRequest::get();
$session = SessionWrapperFactory::getInstance()->getActiveSession();
$csrfToken = CsrfUtils::collectCsrfToken(session: $session);
$moduleDir = dirname(__DIR__);
$client = new Client();
$openemrVersion = (string) (new VersionService())->getSoftwareVersion();
$error = '';
$notice = '';
$profile = PracticeProfile::load();

// Gate 1: below 8.6 MedEx still ships in core, so this module has nothing to do
// there and must not touch the working legacy setup.
$globalsBag = OpenEMR\Core\OEGlobalsBag::getInstance();
$vMajor = $globalsBag->getInt('v_major');
$vMinor = $globalsBag->getInt('v_minor');
$minimumVersionMet = $vMajor > 8 || ($vMajor === 8 && $vMinor >= 6);

if (!$minimumVersionMet) {
    $documentationUrl = $globalsBag->getWebRoot() . '/interface/modules/custom_modules/oe-module-medex/README.md';
    Header::setupHeader();
    echo '<!DOCTYPE html><html><head><title>' . xlt('MedEx Onboarding') . '</title>';
    Header::setupHeader();
    echo '<link rel="stylesheet" href="https://api.hipaabank.net/cart/upload/medex_ui.css">'
        . '<style>body.mx-ui{background:var(--mx-bg,#e9eef4);margin:0}.box{max-width:720px;margin:60px auto;background:#fff;border:1px solid #d7dee8;'
        . 'border-radius:12px;padding:28px 30px}.box h1{font-size:22px;margin:0 0 10px;color:var(--mx-primary,#153a63)}</style></head>'
        . '<body class="mx-ui"><div class="box"><h1>' . xlt('This OpenEMR is too old for the MedEx Onboarding module') . '</h1>'
        . '<p>' . text(sprintf(xl('This module needs OpenEMR 8.6 or later. This server runs OpenEMR %s.'), $openemrVersion)) . '</p>'
        . '<p><strong>' . xlt('Nothing has been changed.') . '</strong> '
        . xlt('If you are a current MedEx customer, keep using MedEx in this OpenEMR as you do today.') . '</p>'
        . '<p>' . xlt('Upgrade OpenEMR first, then open this page again to connect your MedEx account.') . '</p>'
        . '<p><a class="mx-btn mx-btn-primary" href="' . attr($documentationUrl) . '" target="_blank">' . xlt('Read the module instructions') . '</a></p>'
        . '</div></body></html>';
    exit;
}


/** Shown once MedEx is installed: OpenEMR builds its menus at login, so the next step is logging in again. */
$medexRenderInstalled = static function (string $version): void {
    $logout = OpenEMR\Core\OEGlobalsBag::getInstance()->getWebRoot() . '/interface/logout.php';
    echo '<!DOCTYPE html><html><head>';
    Header::setupHeader();
    echo '<title>' . xlt('MedEx installed') . '</title><link rel="stylesheet" href="https://api.hipaabank.net/cart/upload/medex_ui.css">'
        . '<style>body.mx-ui{background:var(--mx-bg,#e9eef4);margin:0}.box{max-width:640px;margin:60px auto;background:#fff;border:1px solid #d7dee8;'
        . 'border-radius:12px;padding:28px 30px}.box h1{font-size:22px;margin:0 0 10px;color:var(--mx-primary,#153a63)}</style></head>'
        . '<body class="mx-ui"><div class="box"><h1>' . xlt('MedEx is installed') . '</h1><p>'
        . text(sprintf(xl('Your MedEx subscription is active and MedEx %s is installed.'), $version)) . '</p><p><strong>'
        . xlt('Log out of OpenEMR and log back in to see MedEx in your menus.') . '</strong></p>'
        . '<p><a class="mx-btn mx-btn-primary" target="_top" href="' . attr($logout) . '">' . xlt('Log out now') . '</a></p></div></body></html>';
};

/** MedEx password shape: at least 8 characters with a capital letter, a number and a symbol. */
$medexPasswordHasShape = (static fn(string $password): bool => strlen($password) >= 8 && preg_match('/[A-Z]/', $password) === 1
    && preg_match('/[0-9]/', $password) === 1 && preg_match('/[^A-Za-z0-9]/', $password) === 1);

/** True when the password is the signed-in user's OpenEMR password; MedEx must have its own. */
$medexIsOpenEmrPassword = static function (string $password, int $userId): bool {
    $hash = QueryUtils::fetchSingleValue("SELECT `password` FROM `users_secure` WHERE `id` = ?", 'password', [$userId]);
    $candidate = $password;
    return is_string($hash) && $hash !== '' && AuthHash::passwordVerify($candidate, $hash);
};

if ($request->getMethod() === 'POST') {
    if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), session: $session)) {
        CsrfUtils::csrfNotVerified();
    }
    $action = $request->request->getString('action');
    $credentials = Credentials::load();

    $newPassword = $request->request->getString('password');
    if ($action === 'create' && $profile->missing() !== []) {
        // The account is created from OpenEMR's primary facility; nothing typed in can stand in for it.
        $error = xl('Finish setting up OpenEMR first (see below).');
    } elseif ($action === 'create' && !$medexPasswordHasShape($newPassword)) {
        $error = xl('Your MedEx password needs at least 8 characters, including 1 capital letter, 1 number and 1 symbol (for example ! @ # $).');
    } elseif ($action === 'create' && $medexIsOpenEmrPassword($newPassword, is_numeric($session->get('authUserID')) ? (int) $session->get('authUserID') : 0)) {
        $error = xl('Choose a password just for MedEx. Do not reuse your OpenEMR password.');
    } elseif ($action === 'connect' || $action === 'create') {
        $email = trim($request->request->getString('email'));
        $fields = [
            'email' => $email,
            'password' => $request->request->getString('password'),
            'ehr' => 'openemr',
            'ehr_version' => $openemrVersion,
        ];
        if ($action === 'create') {
            // Terms, BAA and software licence are read and signed in MedEx's hosted onboarding, next.
            $fields += [
                'source' => 'onboarding_stub',
                'agreements_deferred' => '1',
                'practice_name' => $profile->get('name'),
                'phone' => $profile->get('phone'),
                'street' => $profile->get('street'),
                'city' => $profile->get('city'),
                'state' => $profile->get('state'),
                'postcode' => $profile->get('postal_code'),
                'country_code' => $profile->get('country_code') !== '' ? $profile->get('country_code') : 'US',
            ];
        }
        $reply = $client->post('register', $fields, 45);
        if (($reply['success'] ?? false) !== true && ($reply['requires_ip_rebind'] ?? false) === true) {
            // Last connected from another network: MedEx e-mails a code to the account address.
            $req = $client->post('request_ip_rebind', ['email' => $email, 'password' => $fields['password']]);
            if (($req['success'] ?? false) === true && is_string($req['request_token'] ?? null) && $req['request_token'] !== '') {
                $reqToken = $req['request_token'];
                SessionUtil::setSession('medex_ip_rebind', ['email' => $email, 'token' => $reqToken]);
                $notice = xl('This MedEx account was last connected from a different network. We e-mailed a verification code to the MedEx account address. Enter it below.');
            } else {
                $errReq = $req['error'] ?? xl('MedEx could not send a verification code.');
                $error = is_string($errReq) ? $errReq : xl('MedEx could not send a verification code.');
            }
        } elseif (($reply['success'] ?? false) === true && is_string($reply['api_key'] ?? null) && $reply['api_key'] !== '' && is_numeric($reply['practice_id'] ?? null) && (int) $reply['practice_id'] > 0) {
            $practiceId = (int) $reply['practice_id'];
            $apiKey = (string) $reply['api_key'];
            Credentials::save($practiceId, $apiKey, $email);
            $notice = xl('Connected to MedEx. Review your providers and facilities below, then send them when you are ready.');
        } elseif (($reply['pending_review'] ?? false) === true) {
            $msg = $reply['message'] ?? xl('MedEx is reviewing your signup and will contact you.');
            $notice = is_string($msg) ? $msg : xl('MedEx is reviewing your signup and will contact you.');
        } else {
            $errMsg = $reply['error'] ?? $reply['message'] ?? xl('MedEx could not connect this account.');
            $error = is_string($errMsg) ? $errMsg : xl('MedEx could not connect this account.');
        }
    } elseif ($action === 'confirm_rebind' && is_array($session->get('medex_ip_rebind'))) {
        $pending = $session->get('medex_ip_rebind');
        $pendingEmail = is_string($pending['email'] ?? null) ? $pending['email'] : '';
        $pendingToken = is_string($pending['token'] ?? null) ? $pending['token'] : '';
        $confirm = $client->post('confirm_ip_rebind', ['email' => $pendingEmail, 'password' => $newPassword,
            'request_token' => $pendingToken, 'otp_code' => trim($request->request->getString('otp_code'))]);
        if (($confirm['success'] ?? false) === true) {
            SessionUtil::unsetSession('medex_ip_rebind');
            $reply = $client->post('register', ['email' => $pendingEmail, 'password' => $newPassword, 'ehr' => 'openemr',
                'ehr_version' => $openemrVersion], 45);
            if (($reply['success'] ?? false) === true && is_string($reply['api_key'] ?? null) && $reply['api_key'] !== '' && is_numeric($reply['practice_id'] ?? null) && (int) $reply['practice_id'] > 0) {
                $practiceId = (int) $reply['practice_id'];
                $apiKey = (string) $reply['api_key'];
                Credentials::save($practiceId, $apiKey, $pendingEmail);
                $notice = xl('Verified and connected to MedEx. Review your providers and facilities below, then send them when you are ready.');
            } else {
                $errMsg = $reply['error'] ?? xl('MedEx could not connect this account.');
                $error = is_string($errMsg) ? $errMsg : xl('MedEx could not connect this account.');
            }
        } else {
            $errMsg = $confirm['error'] ?? xl('That code did not verify. Check it and try again.');
            $error = is_string($errMsg) ? $errMsg : xl('That code did not verify. Check it and try again.');
        }
    } elseif ($action === 'cancel_rebind') {
        SessionUtil::unsetSession('medex_ip_rebind');
    } elseif ($action === 'sync_roster' && $credentials !== null) {
        $roster = (new RosterSync($client))->send($credentials);
        $rosterError = $roster['error'] ?? xl('Could not send providers.');
        $notice = ($roster['success'] ?? false) === true
            ? xl('Providers and facilities sent to MedEx.')
            : (is_string($rosterError) ? $rosterError : xl('Could not send providers.'));
    } elseif ($action === 'install' && $credentials !== null) {
        $result = (new Installer($client, $moduleDir))->install($credentials, $openemrVersion);
        if ($result['ok']) {
            // The full module now occupies this folder, but this request is still running the onboarding
            // code, so it can say what happens next. Menus are built at login, hence the log-out step.
            $medexRenderInstalled($result['version']);
            exit;
        }
        $error = $result['error'];
    } elseif ($action === 'forget') {
        Credentials::forget();
        $notice = xl('This OpenEMR is no longer connected to that MedEx account.');
    }
}

$credentials = Credentials::load();
$status = null;
$hostedUrl = '';
if ($credentials !== null) {
    $status = $client->post('onboarding_status', $credentials->authFields());
    if (($status['success'] ?? false) === true) {
        $link = $client->post('onboarding_link', $credentials->authFields());
        $urlRaw = $link['url'] ?? '';
        $url = is_string($urlRaw) ? $urlRaw : '';
        $hostedUrl = str_starts_with($url, 'https://') ? $url : '';
    } elseif ($error === '') {
        $error = xl('The MedEx account saved in this OpenEMR could not be verified. Sign in again below.');
    }
}
$connected = $credentials !== null && ($status['success'] ?? false) === true;
?>
<?php
// Progress for the step tracker: 1 account, 2 agreements, 3 providers & payment, 4 install.
$stepRaw = $status['step'] ?? 2;
$step = !$connected ? 1 : max(2, min(4, is_numeric($stepRaw) ? (int) $stepRaw : 2));
$stepLabels = [1 => xl('Account'), 2 => xl('Agreements'), 3 => xl('Providers & payment'), 4 => xl('Install MedEx')];
?>
<!DOCTYPE html>
<html>
<head>
    <?php Header::setupHeader(); ?>
    <title><?php echo xlt('MedEx Onboarding'); ?></title>
    <?php // MedEx's own stylesheet (its design tokens), served by MedEx so its look is not copied into OpenEMR. ?>
    <link rel="stylesheet" href="https://api.hipaabank.net/cart/upload/medex_ui.css">
    <style>
        /* Layout for this page only; colours, radii and type come from the MedEx --mx-* tokens. */
        body.mx-ui { background: var(--mx-bg, #e9eef4); margin: 0; }
        .mx-ui .onb-head { background: var(--mx-primary, #153a63); color: #fff; padding: 18px 28px; }
        .mx-ui .onb-head h1 { font-size: 22px; font-weight: 600; margin: 0; letter-spacing: .2px; }
        .mx-ui .onb-head p { margin: 4px 0 0; opacity: .85; font-size: 13.5px; }
        .mx-ui .onb-wrap { max-width: 1100px; margin: 0 auto; padding: 22px 28px 40px; }
        .mx-ui .onb-steps { display: flex; gap: 10px; margin-bottom: 18px; flex-wrap: wrap; }
        .mx-ui .onb-step { flex: 1; min-width: 170px; display: flex; align-items: center; gap: 10px; padding: 10px 14px;
            background: var(--mx-panel-solid, #fff); border: 1px solid var(--mx-border); border-radius: var(--mx-radius-card, 10px);
            font-size: 13px; color: var(--mx-muted); }
        .mx-ui .onb-step b { width: 24px; height: 24px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center;
            background: var(--mx-bg-accent, #dbe7f3); color: var(--mx-primary); font-size: 12px; }
        .mx-ui .onb-step.now { border-color: var(--mx-accent, #2f80ed); color: var(--mx-text); font-weight: 600; }
        .mx-ui .onb-step.now b { background: var(--mx-accent, #2f80ed); color: #fff; }
        .mx-ui .onb-step.done b { background: var(--mx-primary); color: #fff; }
        .mx-ui .onb-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 18px; }
        .mx-ui .mx-card { padding: 20px 22px; }
        .mx-ui .mx-card h2 { font-size: 16px; font-weight: 600; margin: 0 0 12px; color: var(--mx-primary); }
        .mx-ui .onb-field { margin-bottom: 12px; }
        .mx-ui .onb-field label { display: block; font-size: 12.5px; font-weight: 600; color: var(--mx-muted); margin-bottom: 4px; }
        .mx-ui .onb-field input { width: 100%; box-sizing: border-box; padding: 9px 11px; font: inherit; font-size: 14px;
            border: 1px solid var(--mx-border); border-radius: var(--mx-radius-control, 8px); background: #fff; }
        .mx-ui .onb-field input:focus { outline: 2px solid var(--mx-accent, #2f80ed); outline-offset: 0; }
        .mx-ui .onb-check { display: flex; gap: 8px; align-items: flex-start; font-size: 13.5px; margin: 6px 0; }
        .mx-ui .onb-check a, .mx-ui a { color: var(--mx-accent, #2f80ed); }
        .mx-ui .mx-btn { cursor: pointer; padding: 8px 16px; font-size: 14px; }
        .mx-ui .mx-btn[disabled] { opacity: .5; cursor: not-allowed; }
        .mx-ui .onb-note { padding: 11px 14px; border-radius: var(--mx-radius-card, 10px); margin-bottom: 14px; font-size: 13.5px;
            border: 1px solid var(--mx-border); background: var(--mx-tint-info, #dcebfa); }
        .mx-ui .onb-note.err { background: var(--mx-tint-alert, #ffd6d6); }
        .mx-ui .onb-note.ok { background: var(--mx-tint-active, #c9e9d2); }
        .mx-ui .onb-note.warn { background: var(--mx-tint-wait, #ffe9b8); }
        .mx-ui .onb-bar { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 14px; }
        .mx-ui .onb-bar form { margin: 0; }
        .mx-ui .onb-frame { width: 100%; height: 1100px; border: 1px solid var(--mx-border); border-radius: var(--mx-radius-panel, 22px);
            background: var(--mx-panel-solid, #fff); box-shadow: var(--mx-card-shadow); }
    </style>
</head>
<body class="mx-ui">
<div class="onb-head">
    <h1><?php echo xlt('MedEx Onboarding'); ?></h1>
    <p><?php echo xlt('Appointment reminders, messaging and scheduling for your practice. Connect your MedEx account, finish setup, then install MedEx.'); ?></p>
</div>
<div class="onb-wrap">
    <div class="onb-steps">
        <?php foreach ($stepLabels as $n => $label) {
            ?>
            <div class="onb-step <?php echo $n < $step ? 'done' : ($n === $step ? 'now' : ''); ?>"><b><?php echo $n < $step ? '&#10003;' : (int) $n; ?></b><?php echo text($label); ?></div>
            <?php
        } ?>
    </div>

    <?php if ($error !== '') {
        ?><div class="onb-note err"><?php echo text($error); ?></div><?php } ?>
    <?php if ($notice !== '') {
        ?><div class="onb-note ok"><?php echo text($notice); ?></div><?php } ?>

    <?php $rebind = $session->get('medex_ip_rebind'); if (!$connected && is_array($rebind)) {
        ?>
        <div class="mx-card" style="max-width:520px">
            <h2><?php echo xlt('Verify this network'); ?></h2>
            <p class="mx-muted"><?php echo xlt('Enter the code MedEx e-mailed to'); ?> <strong><?php echo text(is_string($rebind['email'] ?? null) ? $rebind['email'] : ''); ?></strong>, <?php echo xlt('and your MedEx password again.'); ?></p>
            <form method="post">
                <input type="hidden" name="csrf_token_form" value="<?php echo attr($csrfToken); ?>">
                <input type="hidden" name="action" value="confirm_rebind">
                <div class="onb-field"><label><?php echo xlt('Verification code'); ?></label><input type="text" name="otp_code" required inputmode="numeric" autocomplete="one-time-code"></div>
                <div class="onb-field"><label><?php echo xlt('MedEx password'); ?></label><input type="password" name="password" required autocomplete="current-password"></div>
                <button class="mx-btn mx-btn-primary" type="submit"><?php echo xlt('Verify and connect'); ?></button>
            </form>
            <form method="post" style="margin-top:10px"><input type="hidden" name="csrf_token_form" value="<?php echo attr($csrfToken); ?>"><input type="hidden" name="action" value="cancel_rebind">
                <button class="mx-btn" type="submit"><?php echo xlt('Start over'); ?></button></form>
        </div>
    <?php } elseif (!$connected) { ?>
        <?php if ($credentials === null) { ?>
            <div class="onb-note"><?php echo xlt('If this practice used MedEx before this OpenEMR upgrade, its reminders are paused until onboarding is finished.'); ?></div>
        <?php } ?>
        <div class="onb-grid">
            <div class="mx-card">
                <h2><?php echo xlt('I already have a MedEx account'); ?></h2>
                <form method="post">
                    <input type="hidden" name="csrf_token_form" value="<?php echo attr($csrfToken); ?>">
                    <input type="hidden" name="action" value="connect">
                    <div class="onb-field"><label><?php echo xlt('MedEx e-mail'); ?></label><input type="email" name="email" required value="<?php echo attr($credentials->username ?? ''); ?>"></div>
                    <div class="onb-field"><label><?php echo xlt('MedEx password'); ?></label><input type="password" name="password" required autocomplete="current-password"></div>
                    <button class="mx-btn mx-btn-primary" type="submit"><?php echo xlt('Connect'); ?></button>
                </form>
            </div>
            <div class="mx-card">
                <h2><?php echo xlt('Create a MedEx account'); ?></h2>
                <?php $missing = $profile->missing(); ?>
                <?php if ($missing !== []) { ?>
                    <div class="onb-note warn">
                        <strong><?php echo xlt('OpenEMR is not set up for this practice yet.'); ?></strong>
                        <?php echo xlt('MedEx creates your account from the facility marked as Primary Business Entity in Administration > Clinic > Facilities. Missing'); ?>:
                        <?php echo text(implode(', ', $missing)); ?>.
                    </div>
                <?php } else { ?>
                    <p class="mx-muted" style="margin:0 0 4px"><?php echo xlt('Your account will be created for'); ?></p>
                    <p style="margin:0 0 6px"><strong><?php echo text($profile->get('name')); ?></strong><br>
                        <?php echo text($profile->get('street')); ?>, <?php echo text($profile->get('city')); ?>, <?php echo text($profile->get('state')); ?> <?php echo text($profile->get('postal_code')); ?><br>
                        <?php echo text($profile->get('phone')); ?></p>
                    <p class="mx-muted" style="font-size:12.5px;margin:0 0 14px"><?php echo xlt('From Administration > Clinic > Facilities (Primary Business Entity). Correct them there if anything is wrong.'); ?></p>
                <?php } ?>
                <form method="post">
                    <input type="hidden" name="csrf_token_form" value="<?php echo attr($csrfToken); ?>">
                    <input type="hidden" name="action" value="create">
                    <div class="onb-field"><label><?php echo xlt('Your e-mail (your MedEx login)'); ?></label><input type="email" name="email" required value="" <?php echo $missing ? 'disabled' : ''; ?>></div>
                    <div class="onb-field"><label><?php echo xlt('Choose a MedEx password'); ?></label><input type="password" name="password" required minlength="8" pattern="(?=.*[A-Z])(?=.*[0-9])(?=.*[^A-Za-z0-9]).{8,}" title="<?php echo xla('At least 8 characters, with 1 capital letter, 1 number and 1 symbol'); ?>" autocomplete="new-password" <?php echo $missing ? 'disabled' : ''; ?>>
                        <div class="mx-muted" style="font-size:12px;margin-top:4px"><?php echo xlt('Choose a unique MedEx password. Do not use your OpenEMR password. At least 8 characters, with 1 capital letter, 1 number and 1 symbol.'); ?></div></div>
                    <p class="mx-muted" style="font-size:12.5px;margin:6px 0 0"><?php echo xlt('Next you will read and sign the MedEx Terms, Business Associate Agreement and Software License.'); ?></p>
                    <p style="margin:14px 0 0"><button class="mx-btn mx-btn-primary" type="submit" <?php echo $missing ? 'disabled' : ''; ?>><?php echo xlt('Create account'); ?></button></p>
                </form>
            </div>
        </div>
    <?php } else { ?>
        <div class="onb-bar">
            <span class="mx-chip"><?php echo xlt('Connected'); ?> &middot; <?php echo xlt('account'); ?> <?php echo text((string) $credentials->practiceId); ?></span>
            <span class="mx-muted"><?php echo text($credentials->username); ?></span>
            <span style="flex:1"></span>
            <?php if ($hostedUrl !== '') { ?>
                <a class="mx-btn" href="<?php echo attr($hostedUrl); ?>" target="_blank" rel="noopener noreferrer"><?php echo xlt('Open onboarding in new window'); ?></a>
            <?php } ?>
            <form method="post">
                <input type="hidden" name="csrf_token_form" value="<?php echo attr($csrfToken); ?>">
                <input type="hidden" name="action" value="sync_roster">
                <button class="mx-btn" type="submit"><?php echo xlt('Send providers'); ?></button>
            </form>
            <form method="post" onsubmit="return confirm(<?php echo xlj('Disconnect this OpenEMR from this MedEx account?'); ?>);">
                <input type="hidden" name="csrf_token_form" value="<?php echo attr($csrfToken); ?>">
                <input type="hidden" name="action" value="forget">
                <button class="mx-btn" type="submit"><?php echo xlt('Use a different account'); ?></button>
            </form>
        </div>
        <?php if ($hostedUrl !== '' && ($status['download_allowed'] ?? false) !== true) { ?>
            <div class="onb-note"><?php echo xlt('Complete Agreements, Providers & payment in the MedEx onboarding below (or open it in a new window). MedEx installs itself as soon as your subscription is active.'); ?></div>
        <?php } ?>

        <?php if (($status['download_allowed'] ?? false) === true) { ?>
            <div class="mx-card" style="margin-bottom:18px;border-color:var(--mx-primary)">
                <h2><?php echo xlt('Subscription active: installing MedEx'); ?></h2>
                <p><?php echo xlt('MedEx is being installed now. The package is verified against MedEx\'s signature before anything is written. When it finishes, log out and back in to see MedEx.'); ?></p>
                <form method="post" id="medex-install-form" onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').innerText = <?php echo xlj('Installing...'); ?>;">
                    <input type="hidden" name="csrf_token_form" value="<?php echo attr($csrfToken); ?>">
                    <input type="hidden" name="action" value="install">
                    <button class="mx-btn mx-btn-primary" type="submit"><?php echo xlt('Install MedEx'); ?></button>
                </form>
            </div>
            <?php if ($error === '') { ?>
                <script>
                    // Paid and released: install straight away. A failure shows here with the button to retry.
                    (function () { var f = document.getElementById('medex-install-form'); if (f) { f.querySelector('button').disabled = true; f.querySelector('button').innerText = <?php echo xlj('Installing...'); ?>; f.submit(); } })();
                </script>
            <?php } ?>
        <?php } ?>

        <?php if ($hostedUrl !== '') { ?>
            <iframe class="onb-frame" src="<?php echo attr($hostedUrl); ?>" title="<?php echo xla('MedEx onboarding'); ?>"></iframe>
        <?php } else { ?>
            <div class="onb-note warn"><?php echo xlt('MedEx onboarding could not be loaded. Reload this page in a moment.'); ?></div>
        <?php } ?>
    <?php } ?>
</div>
<script>
    // MedEx's onboarding page reports its progress; reload once it says the module may be installed.
    window.addEventListener('message', function (event) {
        if (event.origin !== 'https://api.hipaabank.net' || !event.data || event.data.source !== 'medex-onboarding') {
            return;
        }
        if (event.data.download_allowed && !<?php echo ($status['download_allowed'] ?? false) === true ? 'true' : 'false'; ?>) {
            window.location.reload();
        }
    });
</script>
</body>
</html>
