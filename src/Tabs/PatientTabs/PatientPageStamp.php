<?php

/**
 * The patient a page was built for: the patient tab shown when the server built it, and that
 * tab's patient, signed so a page cannot claim another.
 *
 * Header::setupHeader() puts the stamp on each page built while a patient is shown (a meta
 * tag), and public/js/patient-tabs/request-tagging.js sends it back on the page's requests.
 * PatientTabGuard then compares it with the patient tab shown now. Unlike the patient tab the
 * browser works out for a frame, the stamp says what the page was built from, so a page built
 * for one patient keeps saying so whichever frame it ends up in. See
 * docs/multi-patient-tabs.md, "Plan: no wrong-patient writes", 1.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tabs\PatientTabs;

use Composer\Pcre\Preg;
use OpenEMR\Common\Session\SessionWrapperFactory;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class PatientPageStamp
{
    public const HEADER = 'X-OpenEMR-Patient-Page';
    public const FIELD = 'oe_patient_page';
    public const META_NAME = 'oe-patient-page';

    // Keeps these signatures apart from the CSRF tokens made with the same session key.
    private const SUBJECT = 'patient-page';

    public function __construct(public string $tabId, public int $pid)
    {
    }

    /**
     * The stamp for a page built now: the shown patient tab, or null when no patient is
     * shown or the session has no key to sign with (before login).
     */
    public static function forShownPatient(SessionInterface $session, PatientTabSet $tabs): ?string
    {
        $key = self::key($session);
        $active = $tabs->active();
        if ($key === null || $active === null) {
            return null;
        }
        return (new self($active->id, $active->pid))->sign($key);
    }

    /**
     * The meta tag Header::setupHeader() puts on a page built while a patient is shown, or ''
     * (no session yet, no patient shown). For legacy pages, which have nowhere to inject from.
     */
    public static function metaTagForThisPage(): string
    {
        $factory = SessionWrapperFactory::getInstance();
        if (!$factory->isSessionActive()) {
            return '';
        }
        $session = $factory->getActiveSession();
        $stamp = self::forShownPatient($session, PatientTabSet::fromSession($session->get(PatientTabService::SESSION_KEY)));
        if ($stamp === null) {
            return '';
        }
        return '<meta name="' . self::META_NAME . '" content="' . htmlspecialchars($stamp, ENT_QUOTES) . "\" />\n";
    }

    /**
     * The stamp a request carries, if its signature is right; null when it carries none or
     * the signature does not match (made for another session, or changed).
     */
    public static function fromRequestValue(?string $raw, SessionInterface $session): ?self
    {
        $key = self::key($session);
        if ($raw === null || $key === null || !Preg::isMatch('/^([0-9a-f]{1,64})\.([1-9][0-9]{0,18})\.([0-9a-f]{64})$/', $raw, $parts)) {
            return null;
        }
        // Any positive pid (a bigint); a number past PHP_INT_MAX is no patient.
        $pid = filter_var($parts[2], FILTER_VALIDATE_INT);
        if ($pid === false) {
            return null;
        }
        $stamp = new self($parts[1], $pid);
        return hash_equals($stamp->signature($key), $parts[3]) ? $stamp : null;
    }

    public function sign(string $key): string
    {
        return $this->tabId . '.' . $this->pid . '.' . $this->signature($key);
    }

    private function signature(string $key): string
    {
        return hash_hmac('sha256', self::SUBJECT . '|' . $this->tabId . '|' . $this->pid, $key);
    }

    private static function key(SessionInterface $session): ?string
    {
        // The session's CSRF key (CsrfUtils::setupCsrfKey()): private, made at login.
        $key = $session->get('csrf_private_key');
        return is_string($key) && $key !== '' ? $key : null;
    }
}
