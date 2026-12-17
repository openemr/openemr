<?php

/**
 * Serialize and journal browser policy changes inside the native settings transaction.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;

final class TrustedBrowserPolicy
{
    public static function lockForSettingsSave(): void
    {
        if (getenv('OPENEMR_TRUSTED_BROWSER_KEY_FILE')) {
            QueryUtils::querySingleRow('SELECT subject FROM login_browser_generation WHERE subject=0 FOR UPDATE');
        }
    }

    public static function handles(string $field): bool
    {
        return in_array($field, ['trusted_browser_duration', 'trusted_browser_privileged_duration'], true);
    }

    /** Validate, lock and read the previous value before the settings writer replaces it. */
    public static function priorForSave(string $field, string $next): ?array
    {
        $terms = TrustedBrowser::terms($field === 'trusted_browser_privileged_duration');
        if (!in_array($next, $terms, true)) {
            throw new \InvalidArgumentException('Invalid trusted browser duration');
        }
        $row = QueryUtils::querySingleRow('SELECT gl_value FROM globals WHERE gl_name=? AND gl_index=0 FOR UPDATE', [$field]);
        return is_array($row) ? $row : null;
    }

    public static function recordChange(string $field, string $prior, string $next): void
    {
        $terms = TrustedBrowser::terms($field === 'trusted_browser_privileged_duration');
        $detail = $field . ' ' . (in_array($prior, $terms, true) ? $prior : 'unknown') . ' -> ' . $next;
        $actor = SessionWrapperFactory::getInstance()->getActiveSession()->get('authUserID');
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO login_browser_event(actor_id,subject_id,action,device_label,policy_detail,occurred) VALUES (?,0,'policy-change','',?,?)",
            [$actor, $detail, time()]
        );
    }
}
