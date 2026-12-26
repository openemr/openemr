<?php

/**
 * CsrfUtils class.
 *
 *   OpenEMR CSRF prevention strategy:
 *    1. A secret key is created upon login that is stored in session.
 *    2. This key is used to build CSRF tokens via hash_hmac().
 *    3. This mechanism allows creation of infinite CSRF tokens from 1 secret key.
 *    4. Currently creating separate tokens for 'api' and 'default'.
 *    5. Note we are truncating the hash_hmac() hash to 40 characters (rather than
 *       the full 64 of a sha256 hash) so as not to break character limits when
 *       CSRF tokens are used in GET requests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2018-2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Csrf;

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

class CsrfUtils
{
    // Function to create a private csrf key and store as a session variable
    //  Note this key always remains private and never leaves server session. It is used to create
    //  the csrf tokens.
    public static function setupCsrfKey(SessionInterface $session): void
    {
        $privateKey = random_bytes(32);
        $session->set('csrf_private_key', $privateKey);
        if (empty($session->get('csrf_private_key', null))) {
            error_log("OpenEMR Error : OpenEMR is potentially not secure because unable to create the CSRF key.");
        }
    }

    // Function to collect the csrf token
    //  Limiting token size to 40 (truncated 64(sha256 hash size) to 40) to avoid long GET requests
    //  $subject allows creation of different csrf tokens:
    //    Using 'api' for the internal api csrf token
    //    Using 'default' for everything else (for now)
    public static function collectCsrfToken(SessionInterface $session, string $subject = 'default'): string
    {
        $privateKey = $session->get('csrf_private_key', null);
        if ($privateKey === null || $privateKey === '') {
            throw new RuntimeException("OpenEMR is potentially not secure because CSRF key is empty.");
        }
        return substr(hash_hmac('sha256', $subject, (string) $privateKey), 0, 40);
    }

    /**
     * Verify the CSRF token from request input and throw on failure.
     *
     * Combines token extraction, type safety, and verification into a single call.
     * Reads the token from the matching bag of CurrentRequest::get(). A token
     * sent as an array counts as missing.
     *
     * @param 0|1|2|5 $inputType INPUT_POST, INPUT_GET, INPUT_COOKIE, or INPUT_SERVER
     * @param ?SessionInterface $session Defaults to the active session from SessionWrapperFactory
     * @param bool $dieOnFail If true, call csrfNotVerified() (sets 403 and
     *                        exits) instead of throwing. Use for legacy call
     *                        sites that rely on the hard-exit behavior.
     * @throws CsrfInvalidException if the token is missing or invalid (when $dieOnFail is false)
     */
    public static function checkCsrfInput(
        int $inputType,
        ?SessionInterface $session = null,
        string $key = 'csrf_token_form',
        string $subject = 'default',
        bool $dieOnFail = false,
    ): void {
        $session ??= SessionWrapperFactory::getInstance()->getActiveSession();
        $request = CurrentRequest::get();
        $bag = match ($inputType) {
            // Symfony also parses form-encoded PUT, PATCH and DELETE bodies
            // into the request bag, but $_POST holds only a real POST's body.
            INPUT_POST => $request->getRealMethod() === 'POST' ? $request->request : null,
            INPUT_GET => $request->query,
            INPUT_COOKIE => $request->cookies,
            INPUT_SERVER => $request->server,
        };
        $token = $bag?->all()[$key] ?? null;
        if (!is_string($token) || !self::verifyCsrfToken($token, $session, $subject)) {
            if ($dieOnFail) {
                self::csrfNotVerified();
            }
            throw new CsrfInvalidException('CSRF token validation failed');
        }
    }

    /**
     * A plain GET navigation with no query or body parameters carries nothing to protect.
     * Cookies are deliberately ignored: they are not form input.
     */
    public static function verifyFormRequest(Request $request, SessionInterface $session): bool
    {
        if ($request->isMethod('GET') && $request->query->count() === 0 && $request->request->count() === 0) {
            return true;
        }
        $source = $request->request->has('csrf_token_form') ? $request->request : $request->query;
        $token = $source->all()['csrf_token_form'] ?? null;
        if (!is_string($token)) {
            return false;
        }
        return self::verifyCsrfToken($token, $session);
    }

    // Function to verify a csrf_token
    public static function verifyCsrfToken($token, SessionInterface $session, string $subject = 'default'): bool
    {
        $currentToken = self::collectCsrfToken($session, $subject);

        if (in_array($token, [null, '', false], true)) {
            return false;
        }
        return hash_equals($currentToken, $token);
    }

    /**
     * Record a CSRF violation: set HTTP 403, optionally echo and log.
     *
     * Use this when you need to record the failure but handle the
     * response yourself (e.g. return a Response object or throw).
     */
    public static function csrfViolation(bool $toScreen = true, bool $toLog = true): void
    {
        http_response_code(403);
        if ($toScreen) {
            echo xlt('Authentication Error');
        }
        if ($toLog) {
            error_log("OpenEMR CSRF token authentication error");
        }
    }

    /**
     * Record a CSRF violation and terminate the request.
     *
     * @param ?(callable(): void) $beforeExit Optional callback to run before exiting
     *                                         (e.g. render a template, clean up session)
     */
    public static function csrfNotVerified(
        bool $toScreen = true,
        bool $toLog = true,
        ?callable $beforeExit = null,
    ): never {
        self::csrfViolation($toScreen, $toLog);
        if ($beforeExit !== null) {
            $beforeExit();
        }
        exit;
    }
}
