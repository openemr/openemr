<?php

/**
 * Per-request card gate and heartbeat lock, invoked from the module bootstrap.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Smartcard;

use DateTimeImmutable;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;

final class SmartcardRuntime
{
    public static function enforceFromGlobals(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $settings = OpenPgpModuleSettings::fromGlobals();
        if (
            !$settings->isCardLoginEnabled()
            && !$settings->isWebAuthnEnabled()
            && !$settings->isCardLockEnabled()
        ) {
            return;
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $uidRaw = $session->get('authUserID');
        $userId = is_int($uidRaw) ? $uidRaw : (is_string($uidRaw) && ctype_digit($uidRaw) ? (int) $uidRaw : 0);
        if ($userId <= 0) {
            return;
        }

        $script = CurrentRequest::get()->server->getString('SCRIPT_NAME');

        $users = new DbUserSecurityStore();
        $prefs = $users->get($userId);
        $gate = new SessionGate($settings);
        $now = new DateTimeImmutable('now');

        $passedUser = $session->get(SessionGate::SESSION_PASSED_USER);
        $passed = $session->get(SessionGate::SESSION_PASSED) === true
            || $session->get(SessionGate::SESSION_PASSED) === 1
            || $session->get(SessionGate::SESSION_PASSED) === '1';
        $passedUid = is_int($passedUser) ? $passedUser : (is_string($passedUser) && ctype_digit($passedUser) ? (int) $passedUser : 0);
        if ($passed && $passedUid !== $userId) {
            $passed = false;
        }

        $needsStep = $prefs->requiresPostLoginStep(
            $settings->isCardLoginEnabled(),
            $settings->isWebAuthnEnabled(),
        );
        $lock = new CardLockService($settings, $users, $gate);
        $stepSatisfied = !$needsStep || $passed;
        if (
            $stepSatisfied
            && $lock->sessionMustEnd($userId, $now)
            && basename($script) !== 'card-heartbeat.php'
            && basename($script) !== 'logout.php'
        ) {
            self::endSession();
            return;
        }

        if ($gate->shouldRedirectToCardStep(true, $prefs, $passed, $script)) {
            $webRoot = OEGlobalsBag::getInstance()->getWebRoot();
            header('Location: ' . $webRoot . '/interface/modules/custom_modules/oe-module-openpgp/public/card-login.php');
            exit;
        }
    }

    public static function markCardStepPassed(int $userId): void
    {
        SessionUtil::setSession(SessionGate::SESSION_PASSED, true);
        SessionUtil::setSession(SessionGate::SESSION_PASSED_USER, $userId);
        $users = new DbUserSecurityStore();
        $prefs = $users->get($userId);
        $users->save($prefs->withHeartbeat(new DateTimeImmutable('now')));
    }

    public static function endSession(): void
    {
        $webRoot = OEGlobalsBag::getInstance()->getWebRoot();
        header('Location: ' . $webRoot . '/interface/logout.php');
        exit;
    }

    public static function currentUserId(): int
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $uidRaw = $session->get('authUserID');
        return is_int($uidRaw) ? $uidRaw : (is_string($uidRaw) && ctype_digit($uidRaw) ? (int) $uidRaw : 0);
    }
}
