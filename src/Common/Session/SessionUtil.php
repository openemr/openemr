<?php

/**
 * start/destroy session/cookie for OpenEMR or OpenEMR patient-portal or OpenEMR oauth2
 *
 * OpenEMR session/cookie strategy:
 *  1. The vital difference between the OpenEMR and OpenEMR patient-portal/oauth2 session/cookie is the
 *     cookie_httponly setting.
 *     a. For core OpenEMR, need to set cookie_httponly to false, since javascript needs to be able to
 *        access/modify the cookie to support separate logins in OpenEMR. This is important
 *        to support in OpenEMR since the application needs to robustly support access of
 *        separate patients via separate logins by same users. This is done via custom
 *        restore_session() javascript function; session IDs are effectively saved in the
 *        top level browser window.
 *     b. For (patient) portal OpenEMR and oauth2, setting cookie_httponly to true. Since only one patient will
 *        be logging into the patient portal, can set this to true, which will help to prevent XSS
 *        vulnerabilities.
 *  2. Set the cookie_samesite to Strict in in order to prevent csrf vulnerabilities.
 *     Exception to this is the oauth2 session which requires Lax to allow a get request from
 *     outside origin to function correctly. Note the Strict setting also is set in core
 *     OpenEMR restoreSession() javascript function so it is maintained when the session id
 *     is changed in the cookie (also is used in the transmit_form() function in login.php
 *     and standardSessionCookieDestroy() function to avoid browser warnings).
 *  3. Using use_strict_mode, use_cookies, and use_only_cookies to optimize security.
 *  4. Using sid_bits_per_character of 6 to optimize security. This does allow comma to
 *     be used in the session id, so need to ensure properly escape it when modify it in
 *     cookie. Note that this setting is not used in PHP 8.4 and higher since has been deprecated and is forced to
 *     be set to 4 as of this writing (guessing PHP may increase over time to maintain security standards).
 *  5. Using sid_length of 48 to optimize security. Note that this setting is not used in PHP 8.4 and higher since
 *     has been deprecated and is forced to be set to 32 as of this writing (guessing PHP will increase over time to
 *     maintain security standards).
 *  6. Setting gc_maxlifetime to 14400 since defaults for session.gc_maxlifetime is
 *     often too small.
 *  7. For core OpenEMR and oauth2, setting cookie_path to improve security when using different OpenEMR instances
 *     on same server to prevent session conflicts.
 *  8. Centralize session/cookie destroy.
 *  9. Session locking. To prevent session locking, which markedly decreases performance in core OpenEMR
 *     there are 3 functions for setting and unsetting session variables. These allow
 *     running OpenEMR core without session lock (by not allowing writing to session) unless need to
 *     write to session (it will then re-open the session for this). In OpenEMR core, the general strategy
 *     is to use the standard php session locking on code that works on critical session variables during
 *     authorization related scripts and in cases of single process use (such as with command line scripts
 *     and non-local api calls) since there is no performance benefit in single process use.
 *     This no-lock mechanism (via read_and_close) works for both the native file session handler and
 *     the predis-sentinel session handler — the read_and_close option causes PHP to call open/read/close
 *     on the handler immediately, releasing any lock the handler holds.
 *  10. For OpenEMR 6.0.0 added a oauth2 session, which requires following settings:
 *      cookie_samesite = None (In theory, should just need Lax (since just GET requests), however, need None for Smart Apps used
 *                              within OpenEMR to work)
 *      cookie_secure = true (issuer needs to be https, so makes sense to support this setting; also need since
 *                            cookie_samesite is set to None)
 *  11. For OpenEMR 6.0.0 added a api session, which requires following settings:
 *      cookie_secure = true (oauth needs to be https, so makes sense to support this setting)
 *  13. For OpenEMR 7.0.4:
 *      a. Supported early calls to class with the standard class loader, so can use other classes. Note that this class can be
 *         used prior to database connection, so beware of that.
 *      b. Incorporated debug/error logging.
 *      c. Added support for predis redis sentinel mode for session storage.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019-2025 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Session;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Session\Predis\SentinelUtil;
use OpenEMR\Common\Session\Storage\ReadAndCloseNativeSessionStorage;
use SessionHandlerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

class SessionUtil
{
    public const CORE_SESSION_ID = "OpenEMR";
    public const OAUTH_SESSION_ID = 'authserverOpenEMR';

    public const API_SESSION_ID = 'apiOpenEMR';

    public const PORTAL_SESSION_ID = 'PortalOpenEMR';

    public const SETUP_SESSION_ID = 'setupOpenEMR';

    public const APP_COOKIE_NAME = 'App';

    public const API_WEBROOT = '/apis/';

    public const OAUTH_WEBROOT = '/oauth2/';

    public const DEFAULT_GC_MAXLIFETIME = 14400; // 4 hours

    private static ?SessionHandlerInterface $sessionHandler = null;

    /**
     * HttpSessionFactory creates a WriteThroughSession that manages its own write lock.
     * It can differ from the active session held by SessionWrapperFactory.
     */
    public static function setSessionAttribute(SessionInterface $session, string $key, mixed $value): void
    {
        $factory = SessionWrapperFactory::getInstance();
        if ($factory->isSessionActive() && $factory->getActiveSession() === $session) {
            self::withWritableSession(static function (SessionInterface $active) use ($key, $value): void {
                $active->set($key, $value);
            });
            return;
        }

        $session->set($key, $value);
    }

    /**
     * Read, change and write one session attribute while the session is open for
     * writing, so a concurrent request that wrote the same attribute after this
     * request started is not overwritten with a stale copy.
     *
     * @param callable(mixed): mixed $update receives the current value (null if unset) and returns the new one
     */
    public static function updateSessionAttribute(SessionInterface $session, string $key, callable $update): mixed
    {
        if ($session instanceof WriteThroughSession) {
            return $session->update($key, $update);
        }

        $factory = SessionWrapperFactory::getInstance();
        if ($factory->isSessionActive() && $factory->getActiveSession() === $session) {
            $result = null;
            self::withWritableSession(static function (SessionInterface $active) use ($key, $update, &$result): void {
                $result = $update($active->get($key));
                $active->set($key, $result);
            });
            return $result;
        }

        $result = $update($session->get($key));
        $session->set($key, $result);
        return $result;
    }

    /**
     * @param string|array<string, mixed> $session_key_or_array
     */
    public static function setSession(string|array $session_key_or_array, $session_value = null): void
    {
        self::withWritableSession(static function (SessionInterface $session) use ($session_key_or_array, $session_value): void {
            if (is_array($session_key_or_array)) {
                foreach ($session_key_or_array as $key => $value) {
                    $session->set($key, $value);
                }
            } else {
                $session->set($session_key_or_array, $session_value);
            }
        });

        ServiceContainer::getLogger()->debug("SessionUtil: set session value", [
            'session_key_or_array' => $session_key_or_array,
            'session_value' => $session_value
        ]);
    }

    /**
     * @param string|array<int, string> $session_key_or_array
     */
    public static function unsetSession(string|array $session_key_or_array): void
    {
        self::withWritableSession(static function (SessionInterface $session) use ($session_key_or_array): void {
            if (is_array($session_key_or_array)) {
                foreach ($session_key_or_array as $value) {
                    $session->remove($value);
                }
            } else {
                $session->remove($session_key_or_array);
            }
        });

        ServiceContainer::getLogger()->debug("SessionUtil: unset session value", [
            'session_key_or_array' => $session_key_or_array
        ]);
    }

    /**
     * @param array<string, mixed> $setArray
     * @param array<int, string> $unsetArray
     */
    public static function setUnsetSession(array $setArray = [], array $unsetArray = []): void
    {
        self::withWritableSession(static function (SessionInterface $session) use ($setArray, $unsetArray): void {
            foreach ($setArray as $key => $value) {
                $session->set($key, $value);
            }

            foreach ($unsetArray as $value) {
                $session->remove($value);
            }
        });

        ServiceContainer::getLogger()->debug("SessionUtil: set numerous session values", $setArray);
        ServiceContainer::getLogger()->debug("SessionUtil: unset numerous session values", $unsetArray);
    }

    /**
     * Clears all session variables without destroying the session.
     * Safe with read_and_close — reopens for writing if needed.
     */
    public static function clearSession(): void
    {
        self::withWritableSession(static function (SessionInterface $session): void {
            $session->clear();
        });

        ServiceContainer::getLogger()->debug("SessionUtil: cleared all session variables");
    }

    /**
     * Executes the given callback with a writable session. If the session was
     * opened with read_and_close, it is reopened for writing before the callback
     * and closed (lock released) immediately after.
     */
    private static function withWritableSession(callable $fn): void
    {
        $factory = SessionWrapperFactory::getInstance();
        $session = $factory->getActiveSession();
        $storage = $factory->getActiveStorage();

        $reopenedStorage = null;
        if ($storage instanceof ReadAndCloseNativeSessionStorage && $storage->isClosedByReadAndClose()) {
            $storage->reopenForWriting();
            $reopenedStorage = $storage;
        }

        try {
            $fn($session);
        } finally {
            $reopenedStorage?->finishWriting();
        }
    }

    public static function portalSessionCookieDestroy(): void
    {
        SessionWrapperFactory::getInstance()->destroyPortalSession();

        ServiceContainer::getLogger()->debug("SessionUtil: destroyed portal session");
    }

    public static function oauthSessionCookieDestroy(): void
    {
        self::standardSessionCookieDestroy();
        ServiceContainer::getLogger()->debug("SessionUtil: destroyed oauth session");
    }

    public static function setupScriptSessionStart(): void
    {
        $settings = SessionConfigurationBuilder::forSetup();
        $handler = self::getSessionHandler();
        $storage = new NativeSessionStorage($settings->toSessionStartOptions(), $handler);
        $session = new Session($storage);
        $session->start();
        SessionWrapperFactory::getInstance()->setActiveSession($session);
        ServiceContainer::getLogger()->debug("SessionUtil: started setup script session");
    }

    public static function setupScriptSessionCookieDestroy(): void
    {
        SessionWrapperFactory::getInstance()->destroySetupSession();
        ServiceContainer::getLogger()->debug("SessionUtil: destroyed setup script session");
    }

    private static function standardSessionCookieDestroy(): void
    {
        $sessionName = session_name();

        // Destroy the cookie
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires' => time() - 42000,
                'path' => $params["path"],
                'domain' => $params["domain"],
                'secure' => $params["secure"],
                'httponly' => $params["httponly"],
                'samesite' => $params["samesite"]
            ]
        );

        // Destroy the session if active.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        ServiceContainer::getLogger()->debug("SessionUtil: destroyed session and cookie", [
            'session_name' => $sessionName,
        ]);
    }

    public static function setAppCookie(string $appType): void
    {
        setcookie(
            self::APP_COOKIE_NAME,
            $appType,
            [
                'expires' => time() + 31536000, // 1 year
                'path' => '/',
                // This permits the app cookie to work in non-https dev environments. It's not a sensitive value.
                'secure' => false,
                'httponly' => true,
                'samesite' => Cookie::SAMESITE_STRICT
            ]
        );
    }

    public static function getAppCookie(): string
    {
        return $_COOKIE['App'] ?? '';
    }

    /**
     * Get the session handler based on environment settings.
     */
    public static function getSessionHandler(): ?SessionHandlerInterface
    {
        if (!isset(self::$sessionHandler)) {
            // handler defaults to symfony default handler, but if using predis sentinel, then get that handler
            $handler = null;
            if (!empty(getenv('SESSION_STORAGE_MODE', true)) && getenv('SESSION_STORAGE_MODE', true) === "predis-sentinel") {
                ServiceContainer::getLogger()->debug("SessionUtil: using predis sentinel session storage mode");
                $handler = (new SentinelUtil())->configure(self::DEFAULT_GC_MAXLIFETIME);
            }
            self::$sessionHandler = $handler;
        }
        return self::$sessionHandler;
    }
}
