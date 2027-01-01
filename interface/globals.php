<?php

/**
 * Default values for optional variables that are allowed to be set by callers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2018-2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2025 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use Dotenv\Dotenv;
use OpenEMR\BC\Deprecation;
use OpenEMR\BC\DeprecationMode;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\PreAuthModuleGate;
use OpenEMR\Common\CodeTypes\CodeTypeRegistry;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Http\SecurityHeaders\LegacySecurityHeaders;
use OpenEMR\Common\Http\SecurityHeaders\SecurityHeaderPolicy;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\CoreEventSubscribers;
use OpenEMR\Core\ErrorHandler;
use OpenEMR\Core\ErrorHandlingMode;
use OpenEMR\Core\Kernel;
use OpenEMR\Core\ModulesApplication;
use OpenEMR\Core\OEEnvBag;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Core\VersionFile;
use OpenEMR\Services\LBF\Bootstrap;

// Set up autoloader as early as possible
require_once __DIR__ . '/../vendor/autoload.php';

// Refuse to run as root from the CLI. No OpenEMR CLI script needs root,
// and a root-owned write here would brick the web server later. See
// RootCliGuard for details. Skipped under PHPUnit so CI bootstraps that
// load globals.php as root aren't tripped — RootCliGuard's own tests
// invoke the guard directly and bypass this carveout.
if (!defined('PHPUNIT_COMPOSER_INSTALL')) {
    OpenEMR\Common\Command\RootCliGuard::assertNotRoot();
}

// Checks if the server's PHP version is compatible with OpenEMR:
$response = OpenEMR\Common\Compatibility\Checker::checkPhpVersion();
if ($response !== true) {
    http_response_code(500);
    die(htmlspecialchars($response));
}
// Is this windows or non-windows? Create a boolean definition.
if (!defined('IS_WINDOWS')) {
    define('IS_WINDOWS', (stripos(PHP_OS, 'WIN') === 0));
}

// The webserver_root and web_root are now automatically collected.
// If not working, can set manually below.
// Auto collect the full absolute directory path for openemr.
$webserver_root = dirname(__FILE__, 2);
if (IS_WINDOWS) {
    $webserver_root = str_replace("\\", "/", $webserver_root);
}

/**
 * Allow a `.env` file to be read in and applied as $_SERVER variables.
 *
 * This allows to define a "development" environment which can then load up
 * different variables and reporting/debugging functionality. Should be used in
 * development only, not for production
 *
 * @link https://www.open-emr.org/wiki/index.php/Dotenv_Usage
 */
if (file_exists("{$webserver_root}/.env")) {
    Dotenv::createImmutable($webserver_root)->load();
}

if (($_ENV['OPENEMR_DEPRECATION_MODE'] ?? getenv('OPENEMR_DEPRECATION_MODE')) === 'error') {
    Deprecation::$mode = DeprecationMode::Error;
}

(new LegacySecurityHeaders(SecurityHeaderPolicy::fromEnvironment(OEEnvBag::getInstance())))->register();

$logger = ServiceContainer::getLogger();

// Set up exception handling: ensure that any uncaught exceptions have some
// guaranteed way of reaching the logs, regardless of other settings.
$handler = new ErrorHandler(
    logger: $logger,
    rf: ServiceContainer::getResponseFactory(),
    sf: ServiceContainer::getStreamFactory(),
    errorMode: ErrorHandlingMode::Log,
    shouldDisplayErrors: ($_ENV['OPENEMR__ENVIRONMENT'] ?? null) === 'dev',
);
$handler->installExceptionHandler();
$handler->installErrorHandler();


// Throw error if the php openssl module is not installed.
if (!(extension_loaded('openssl'))) {
    http_response_code(500);
    $logger->critical('OpenEMR is not working since the php openssl module is not installed');
    echo "OpenEMR Error : OpenEMR is not working since the php openssl module is not installed.";
    exit(1);
}
// Throw error if the openssl aes-256-cbc cipher is not available.
if (!(in_array('aes-256-cbc', openssl_get_cipher_methods()))) {
    http_response_code(500);
    $logger->critical('OpenEMR is not working since the openssl aes-256-cbc cipher is not available');
    echo "OpenEMR Error : OpenEMR is not working since the openssl aes-256-cbc cipher is not available.";
    exit(1);
}


// This is to help debug the ssl mysql connection. This will send messages to php log to show if mysql connections have a cipher set up.
$GLOBALS['debug_ssl_mysql_connection'] = false;

/**
 * HTTP Client SSL Verification
 *
 * For security reasons, these settings are not user-serviceable via UI.
 * Disabling SSL verification for non-loopback addresses on a system with PHI is a violation of §164.312(e)(1) in a HIPAA context.
 *
 * You can get a valid SSL certificate for free at letsencrypt.org.
 *
 * Configuration via environment variables:
 * - OPENEMR_SETTING_http_verify_ssl (true/false/1/0/yes/no)
 * - OPENEMR_SETTING_http_ca_cert (path to CA certificate file, e.g., /var/www/certs/ca-cert.pem)
 *
 * $GLOBALS['http_verify_ssl'] (bool) - Verify SSL certificates for third-party web servers (external APIs) and non-loopback internal addresses
 * $GLOBALS['http_ca_cert'] (string|false) - Path to custom CA certificate file (PEM format) for verifying self-signed certificates
 *
 * SSL Verification Logic:
 * - Loopback addresses (localhost, 127.x.x.x, ::1) → SSL verification always disabled
 * - Non-loopback site_addr_oath (e.g., nginx sidecar) → use http_verify_ssl + optional http_ca_cert
 * - External APIs (rxnav, NPI registry, etc.) → always use http_verify_ssl with system CA bundle
 *
 * The http_ca_cert setting ONLY applies when connecting to site_addr_oath configured to a non-loopback address.
 * It does NOT affect external API calls, which always use the system's default CA bundle.
 *
 * LOOPBACK ADDRESS SECURITY:
 * Loopback addresses (127.0.0.0/8, ::1, localhost) are immune to network-based man-in-the-middle attacks because
 * traffic never leaves the local machine. SSL verification is always disabled for loopback addresses because:
 * - No security benefit (traffic can't be intercepted)
 * - Often fails due to hostname mismatches
 * - Unnecessary complexity for local communication
 *
 * SEPARATE WEB AND APP SERVER:
 * For deployments where the web server runs on a different host than php:
 * 1. Configure "Site Address Override" in Admin > Config > Connectors with the web server hostname (e.g., https://nginx)
 * 2. Since this is NOT a loopback address, http_verify_ssl=true will be used (secure by default)
 * 3. If using self-signed certificates for internal container-to-container communication:
 *    a. Generate a CA certificate and sign your web server's certificate with it
 *    b. Mount the CA certificate into the container at a known path (e.g., /var/www/certs/ca-cert.pem)
 *    c. Set OPENEMR_SETTING_http_ca_cert=/var/www/certs/ca-cert.pem
 *    This allows proper certificate verification even with self-signed certificates.
 */
$GLOBALS['http_verify_ssl'] = filter_var(
    $_ENV['OPENEMR_SETTING_http_verify_ssl'] ?? 'true',
    FILTER_VALIDATE_BOOLEAN,
    FILTER_NULL_ON_FAILURE
) ?? true;  // Verify by default

// Custom CA certificate path for verifying self-signed certificates
// If set, this will be used instead of the system's default CA bundle
$GLOBALS['http_ca_cert'] = $_ENV['OPENEMR_SETTING_http_ca_cert'] ?? false;

// Debug logging for potentially problematic SSL configuration
if (!empty($GLOBALS['http_ca_cert']) && !$GLOBALS['http_verify_ssl']) {
    $logger->warning(
        'OpenEMR SSL Configuration Warning: Custom CA certificate is configured ' .
        '(http_ca_cert={http_ca_cert}) but SSL verification is disabled ' .
        '(http_verify_ssl=false). The CA certificate will be ignored. ' .
        'This may indicate a configuration error.',
        ['http_ca_cert' => $GLOBALS['http_ca_cert']]
    );
}

$ignoreAuth ??= false;

$ignoreAuth_onsite_portal ??= false;

// Collect the apache server document root (and convert to windows slashes, if needed)
$server_document_root = realpath($_SERVER['DOCUMENT_ROOT']);
if (IS_WINDOWS) {
    // convert windows path separators
    $server_document_root = str_replace("\\", "/", $server_document_root);
}

// Auto collect the relative html path, i.e. what you would type into the web
// browser after the server address to get to OpenEMR.
// This removes the leading portion of $webserver_root that it has in common with the web server's document
// root and assigns the result to $web_root. In addition to the common case where $webserver_root is
// /var/www/openemr and document root is /var/www, this also handles the case where document root is
// /var/www/html and there is an Apache "Alias" command that directs /openemr to /var/www/openemr.
$docRootStr = is_string($server_document_root) ? $server_document_root : '';
$commonPrefixLen = strspn($webserver_root ^ $docRootStr, "\0");
// Do not split a directory name in either path when $webserver_root is a sibling Alias
// (e.g. /var/www/html-openemr beside /var/www/html or /var/www/html/public,
// /var/www/openemr beside /var/www/openemr-old, or /var/www/html/openemr beside /var/www/html2).
if (
    $webserver_root !== $docRootStr
    && $commonPrefixLen > 0
    && (
        $commonPrefixLen === strlen($webserver_root)
        || $webserver_root[$commonPrefixLen] !== '/'
        || ($commonPrefixLen < strlen($docRootStr) && $docRootStr[$commonPrefixLen] !== '/')
    )
) {
    $lastSlash = strrpos(substr($webserver_root, 0, $commonPrefixLen), '/');
    $commonPrefixLen = $lastSlash === false ? 0 : $lastSlash;
}
$web_root = substr($webserver_root, $commonPrefixLen);
// Ensure web_root starts with a path separator
if (preg_match("/^[^\/]/", $web_root)) {
    $web_root = "/" . $web_root;
}

// The webserver_root and web_root are now automatically collected in
//  real time per above code. If above is not working, can uncomment and
//  set manually here:
//   $webserver_root = "/var/www/openemr";
//   $web_root =  "/openemr";

$ResolveServerHost = static function (): string {
    $scheme = ($_SERVER['REQUEST_SCHEME'] ?? 'https') . "://";
    $possibleHostSources = ['HTTP_X_FORWARDED_HOST', 'HTTP_HOST', 'SERVER_NAME', 'SERVER_ADDR'];
    $sourceTransformations = [
        "HTTP_X_FORWARDED_HOST" => function ($value): string {
            $elements = explode(',', $value);
            return trim(end($elements));
        }
    ];
    $host = '';
    foreach ($possibleHostSources as $source) {
        if (!empty($host)) {
            break;
        }
        if (empty($_SERVER[$source])) {
            continue;
        }
        $host = $_SERVER[$source];
        if (array_key_exists($source, $sourceTransformations)) {
            $host = $sourceTransformations[$source]($host);
        }
    }
    return rtrim(trim($scheme . $host), "/");
};

// This is the directory that contains site-specific data.  Change this
// only if you have some reason to.
$GLOBALS['OE_SITES_BASE'] = "$webserver_root/sites";

// Composer vendor directory, absolute to the webserver root.
$GLOBALS['vendor_dir'] = "$webserver_root/vendor";

/*
 * Adopt the request the entry point published, or build one on first use for a
 * plain web request. In the REST and OAuth2 paths this file is included from
 * SiteSetupListener, whose scope cannot see the dispatcher's $request — reading
 * through CurrentRequest is what keeps this from becoming a second instance
 * without the api type, token scopes, and session the run has attached.
 */
$restRequest = CurrentRequest::get();

/*
 * OEGlobalsBag is a singleton; reassigning here is safe even if an earlier
 * include already populated it. Selected values are re-set onto the bag
 * throughout the rest of this file.
 */
$globalsBag = OEGlobalsBag::getInstance();
$globalsBag->set('webserver_root', $webserver_root);
$globalsBag->set('web_root', $web_root);
// Absolute path to the location of documentroot directory for use with include statements:
$globalsBag->set('webroot', $web_root);
$globalsBag->set('vendor_dir', $GLOBALS['vendor_dir'] ?? "$webserver_root/vendor");
$globalsBag->set('restRequest', $restRequest);
$globalsBag->set('OE_SITES_BASE', $GLOBALS['OE_SITES_BASE'] ?? "$webserver_root/sites");
$globalsBag->set('debug_ssl_mysql_connection', $GLOBALS['debug_ssl_mysql_connection'] ?? false);
$globalsBag->set('eventDispatcher', $eventDispatcher ?? null);
$globalsBag->set('ignoreAuth_onsite_portal', $ignoreAuth_onsite_portal);

/*
 * If a session does not yet exist, then will start the core OpenEMR session.
 * If a session already exists, then this means portal or oauth2 or api is being used, which
 *   has already created a portal session/cookie, so will bypass setting of
 *   the core OpenEMR session/cookie.
 * $sessionAllowWrite = 1 | true | string then normal operation
 * $sessionAllowWrite = undefined | null | 0  session start for read only then auto
 *   immediate session_write_close.
 * Unless $sessionAllowWrite is true, ensure no session writes are used within the calling
 *   scope of this globals instance. Goal is to unlock session file as quickly as possible
 *   instead of waiting for calling script to complete before releasing flock.
 */
$read_only = empty($sessionAllowWrite);
SessionWrapperFactory::getInstance()->setSessionReadOnly($read_only);

$session = SessionWrapperFactory::getInstance()->getActiveSession();

// Set the site ID if required.  This must be done before any database
// access is attempted.
$siteId = $session->get('site_id');
if (empty($siteId) || !empty($_GET['site'])) {
    if (!empty($_GET['site'])) {
        $tmp = $_GET['site'];
    } else {
        if (empty($ignoreAuth) && empty($ignoreAuth_onsite_portal)) {
            // mdsupport - Don't die if logout menu link is called from expired session.
            // Eliminate this code when close method is available for session management.
            if ((isset($_GET['auth'])) && ($_GET['auth'] == "logout")) {
                $globalsBag->set('login_screen', "login_screen.php");
                $srcdir = "../library";
                $globalsBag->set('srcdir', $srcdir);
                require_once("$srcdir/auth.inc.php");
            }
            throw new \OpenEMR\Common\System\MissingSiteIdException();
        }

        $tmp = $_SERVER['HTTP_HOST'];
        if (!is_dir($GLOBALS['OE_SITES_BASE'] . "/$tmp")) {
            $tmp = "default";
        }
    }

    // for both REST API and browser access we can't proceed unless we have a valid site id.
    // since this is user provided content we need to escape the value but we use htmlspecialchars instead
    // of text() as our helper functions are loaded in later on in this file.
    if (empty($tmp) || preg_match('/[^A-Za-z0-9\\-.]/', (string)$tmp)) {
        http_response_code(400);
        echo "Invalid URL";
        $logger->warning("Request with site id '{site_id}' contains invalid characters.", ['site_id' => $tmp]);
        die();
    }

    if ($siteId !== null && $siteId != $tmp) {
        // This is to prevent using session to penetrate other OpenEMR instances within same multisite module
        SessionUtil::clearSession();
        if (isset($landingpage) && !empty($landingpage)) {
            // OpenEMR Patient Portal use
            header('Location: index.php?' . QueryString::build(['site' => (string)$tmp]));
        } else {
            // Main OpenEMR use
            header('Location: ../login/login.php?' . QueryString::build(['site' => (string)$tmp])); // Assuming in the interface/main directory
        }

        exit(1);
    }

    if ($siteId === null || $siteId != $tmp) {
        SessionUtil::setSession('site_id', $tmp);
    }
}

// Set the site-specific directory path.
$globalsBag->set('OE_SITE_DIR', $globalsBag->getString('OE_SITES_BASE') . "/" . $session->get('site_id'));

// Set a site-specific uri root path.
$globalsBag->set('OE_SITE_WEBROOT', $web_root . "/sites/" . $session->get('site_id'));


// Root directory, relative to the webserver root:
$globalsBag->set('rootdir', "$web_root/interface");
$rootdir = $globalsBag->getString('rootdir');
// Absolute path to the source code include and headers file directory (Full path):
$globalsBag->set('srcdir', "$webserver_root/library");
// Absolute path to the location of documentroot directory for use with include statements:
$globalsBag->set('fileroot', $webserver_root);
// Absolute path to the location of interface directory for use with include statements:
$include_root = "$webserver_root/interface";
$globalsBag->set('include_root', $include_root);

// Static assets directory, relative to the webserver root.
// (it is very likely that this path will be changed in the future))
$globalsBag->set('assets_static_relative', "$web_root/public/assets");

// Relative themes directory, relative to the webserver root.
$globalsBag->set('themes_static_relative', "$web_root/public/themes");

// Relative images directory, relative to the webserver root.
$globalsBag->set('images_static_relative', "$web_root/public/images");

// Static images directory, absolute to the webserver root.
$globalsBag->set('images_static_absolute', "$webserver_root/public/images");

$globalsBag->set('template_dir', $globalsBag->getString('fileroot') . "/templates/");
$globalsBag->set('incdir', $include_root);
// Location of the login screen file
$globalsBag->set('login_screen', $globalsBag->getString('rootdir') . "/login_screen.php");

// Variable set for Eligibility Verification [EDI-271] path
$globalsBag->set('edi_271_file_path', $globalsBag->getString('OE_SITE_DIR') . "/documents/edi/");

try {
    // we inject the eventDispatcher if we have one setup already
    // TODO: @adunsulag is there a better way to do this?
    /** @var Kernel */
    $globalsBag->set("kernel", new Kernel($webserver_root, $web_root, $globalsBag->get('eventDispatcher')));
} catch (\Throwable $e) {
    $logger->error($e->getMessage(), ['exception' => $e]);
    http_response_code(500);
    exit(1);
}

// This will open the openemr mysql connection.
require_once(__DIR__ . "/../library/sql.inc.php");
$globalsBag->set("adodb", $GLOBALS['adodb'] ?? null);
$globalsBag->set("dbh", $GLOBALS['dbh'] ?? null);

// Read the version file. VersionFile evaluates it in its own scope, because
// a require_once here is a no-op when another entry point already included
// version.php, and the $v_* variables would then be undefined in this scope.
// Storing them as null poisons every reader: the keys are present, so
// getString() ignores its default and throws instead.
$versionFile = VersionFile::load(dirname(__DIR__));
$v_major = $versionFile->major;
$v_minor = $versionFile->minor;
$v_patch = $versionFile->patch;
$v_tag = $versionFile->tag;
$v_realpatch = $versionFile->realpatch;
$v_database = $versionFile->database;
$v_acl = $versionFile->acl;
$v_js_includes = $versionFile->jsIncludes;
$globalsBag->set('v_major', $v_major);
$globalsBag->set('v_minor', $v_minor);
$globalsBag->set('v_patch', $v_patch);
$globalsBag->set('v_tag', $v_tag);
$globalsBag->set('v_realpatch', $v_realpatch);
$globalsBag->set('v_database', $v_database);
$globalsBag->set('v_acl', $v_acl);
$globalsBag->set('v_js_includes', $v_js_includes);

ini_set('default_charset', 'utf-8');
$HTML_CHARSET = "UTF-8";
mb_internal_encoding('UTF-8');

// Defaults for specific applications.
$globalsBag->set('weight_loss_clinic', false);
$globalsBag->set('ippf_specific', false);

// Defaults for drugs and products.
$globalsBag->set('inhouse_pharmacy', false);
$globalsBag->set('sell_non_drug_products', 0);

$glrow = sqlQueryNoLog("SHOW TABLES LIKE 'globals'");
if (!empty($glrow)) {
    // Collect user specific settings from user_settings table.
    //
    $gl_user = [];
    $temp_authuserid = '';
    if (!empty($session->get('authUserID'))) {
        $temp_authuserid = $session->get('authUserID');
    }

    if (!empty($temp_authuserid)) {
        $glres_user = sqlStatementNoLog(
            "SELECT `setting_label`, `setting_value` " .
            "FROM `user_settings` " .
            "WHERE `setting_user` = ? " .
            "AND `setting_label` LIKE 'global:%'",
            [$temp_authuserid]
        );
        for ($iter = 0; $row = sqlFetchArray($glres_user); $iter++) {
            // remove global_ prefix from label
            $row['setting_label'] = substr((string)$row['setting_label'], 7);
            $gl_user[$iter] = $row;
        }
    }

    // Set global parameters from the database globals table.
    // Some parameters require custom handling.
    //
    $GLOBALS['language_menu_show'] = [];
    $glres = sqlStatementNoLog(
        "SELECT gl_name, gl_index, gl_value FROM globals " .
        "ORDER BY gl_name, gl_index"
    );
    while ($glrow = sqlFetchArray($glres)) {
        $gl_name = $glrow['gl_name'];
        $gl_value = $glrow['gl_value'];
        // Adjust for user specific settings
        foreach ($gl_user as $setting) {
            if ($gl_name == $setting['setting_label']) {
                $gl_value = $setting['setting_value'];
            }
        }

        if ($gl_name == 'language_menu_other') {
            $GLOBALS['language_menu_show'][] = $gl_value;
        } elseif ($gl_name == 'css_header') {
            // Escape css file name using 'attr' for security (prevent XSS).
            if (!file_exists($webserver_root . '/public/themes/' . attr($gl_value))) {
                $gl_value = 'style_light.css';
            }
            $globalsBag->set($gl_name, $web_root . '/public/themes/' . attr($gl_value) . '?' . QueryString::build(['v' => $v_js_includes]));
            $globalsBag->set('compact_header', $web_root . '/public/themes/compact_' . attr($gl_value) . '?' . QueryString::build(['v' => $v_js_includes]));
            $compact_header = $globalsBag->getString('compact_header');
            $css_header = $globalsBag->get($gl_name);
            $globalsBag->set('css_header', $css_header);
            $temp_css_theme_name = $gl_value;
            $globalsBag->set('temp_css_theme_name', $gl_value);
        } elseif ($gl_name == 'portal_css_header' && $ignoreAuth_onsite_portal) {
            // does patient have a portal theme selected?
            $current_theme = sqlQueryNoLog(
                "SELECT `setting_value` FROM `patient_settings` " .
                "WHERE setting_patient = ? AND `setting_label` = ?",
                [$session->get('pid') ?? 0, 'portal_theme']
            )['setting_value'] ?? null;
            $gl_value = $current_theme ?? null ?: $gl_value;
            $GLOBALS[(string)$gl_name] = $web_root . '/public/themes/' . attr($gl_value) . '?' . QueryString::build(['v' => $v_js_includes]);
            $portal_css_header = $GLOBALS[(string)$gl_name];
            $portal_temp_css_theme_name = $gl_value;
        } elseif ($gl_name == 'weekend_days') {
            $globalsBag->set($gl_name, explode(',', (string)$gl_value));
        } elseif ($gl_name == 'specific_application') {
            if ($gl_value == '2') {
                $globalsBag->set('ippf_specific', true);
            } elseif ($gl_value == '3') {
                $globalsBag->set('weight_loss_clinic', true);
            }
        } elseif ($gl_name == 'inhouse_pharmacy') {
            if ($gl_value) {
                $globalsBag->set('inhouse_pharmacy', true);
            }

            if ($gl_value == '2') {
                $globalsBag->set('sell_non_drug_products', 1);
            } elseif ($gl_value == '3') {
                $globalsBag->set('sell_non_drug_products', 2);
            }
        } elseif ($gl_name == 'gbl_time_zone') {
            // The default PHP time zone is set here if it was specified, and is used
            // as source data for the MySQL time zone here and in some other places
            // where MySQL connections are opened.
            if ($gl_value) {
                date_default_timezone_set($gl_value);
            }

            // Synchronize MySQL time zone with PHP time zone.
            sqlStatementNoLog("SET time_zone = ?", [(new DateTime())->format("P")]);
        } else {
            $globalsBag->set($gl_name, $gl_value);
        }
    }
    // Set any user settings that are not also in GLOBALS.
    // This is for modules support.
    foreach ($gl_user as $setting) {
        if (!$globalsBag->has($setting['setting_label'])) {
            $globalsBag->set($setting['setting_label'], $setting['setting_value']);
        }
    }

    // Language cleanup stuff.
    $globalsBag->set('language_menu_login', false);
    if ((!empty($globalsBag->get('language_menu_show')) && count($globalsBag->get('language_menu_show')) > 1) || $globalsBag->getBoolean('language_menu_showall')) {
        $globalsBag->set('language_menu_login', true);
    }

    // Added this $GLOBALS['concurrent_layout'] set to 3 in order to support legacy forms
    // that may use this; note this global has been removed from the standard codebase.
    $globalsBag->set('concurrent_layout', 3);

    // Additional logic to override theme name.
    // For RTL languages we substitute the theme name with the name of RTL-adapted CSS file.
    $rtl_override = false;
    $rtl_portal_override = false;
    if ($session->has('language_direction') && empty($session->get('patient_portal_onsite_two'))) {
        if (
            $session->get('language_direction') === 'rtl' &&
            !strpos($globalsBag->getString('css_header', ''), 'rtl')
        ) {
            // the $css_header_value is set above
            $rtl_override = true;
        }
    } elseif ($session->has('language_choice')) {
        // this will support the onsite patient portal which will have a language choice but not yet a set language direction
        SessionUtil::setSession('language_direction', getLanguageDir($session->get('language_choice')));
        if (
            $session->get('language_direction') === 'rtl' &&
            !strpos((string)$globalsBag->get('portal_css_header', ''), 'rtl')
        ) {
            // the $css_header_value is set above
            $rtl_portal_override = true;
        }
    } else {
        // session 'language_direction' is not set, so will use the default language
        $default_lang_id = sqlQueryNoLog('SELECT lang_id FROM lang_languages WHERE lang_description = ?', [$GLOBALS['language_default'] ?? '']);
        $globalsBag->set('default_lang_id', $default_lang_id);
        if (getLanguageDir($default_lang_id['lang_id'] ?? '') === 'rtl' && !strpos((string)$GLOBALS['css_header'], 'rtl')) {
            // @todo eliminate 1 SQL query
            $rtl_override = true;
        }
    }

    // change theme name, if the override file exists.
    if ($rtl_override) {
        // the $css_header_value is set above
        $new_theme = 'rtl_' . $temp_css_theme_name;

        // Check file existence
        if (file_exists($webserver_root . '/public/themes/' . $new_theme)) {
            // Escape css file name using 'attr' for security (prevent XSS).
            $GLOBALS['css_header'] = $web_root . '/public/themes/' . attr($new_theme) . '?' . QueryString::build(['v' => $v_js_includes]);
            $css_header = $GLOBALS['css_header'];
            $GLOBALS['compact_header'] = $web_root . '/public/themes/rtl_compact_' . attr($temp_css_theme_name) . '?' . QueryString::build(['v' => $v_js_includes]);
            $compact_header = $GLOBALS['compact_header'];
        } else {
            // throw a warning if rtl'ed file does not exist.
            $logger->warning("Missing theme file {path}", ['path' => $webserver_root . '/public/themes/' . $new_theme]);
        }
    }

    // change portal theme name, if the override file exists.
    if ($rtl_portal_override) {
        // the $css_header_value is set above
        $new_theme = 'rtl_' . $portal_temp_css_theme_name;

        // Check file existence
        if (file_exists($webserver_root . '/public/themes/' . $new_theme)) {
            // Escape css file name using 'attr' for security (prevent XSS).
            $GLOBALS['portal_css_header'] = $web_root . '/public/themes/' . attr($new_theme) . '?' . QueryString::build(['v' => $v_js_includes]);
            $globalsBag->set('portal_css_header', $GLOBALS['portal_css_header']);
            $portal_css_header = $globalsBag->getString('portal_css_header');
        } else {
            // throw a warning if rtl'ed file does not exist.
            $logger->warning("Missing theme file {path}", ['path' => $webserver_root . '/public/themes/' . $new_theme]);
        }
    }
    unset($temp_css_theme_name, $new_theme, $rtl_override, $rtl_portal_override, $portal_temp_css_theme_name);
    // end of RTL section

    //
    // End of globals table processing.
} else {
    // Temporary stuff to handle the case where the globals table does not
    // exist yet.  This will happen in sql_upgrade.php on upgrading to the
    // first release containing this table.
    $globalsBag->set('language_menu_login', true);
    $globalsBag->set('language_menu_showall', true);
    $globalsBag->set('language_menu_show', ['English (Standard)', 'Swedish']);
    $globalsBag->set('language_default', "English (Standard)");
    $globalsBag->set('translate_layout', true);
    $globalsBag->set('translate_lists', true);
    $globalsBag->set('translate_gacl_groups', true);
    $globalsBag->set('translate_form_titles', true);
    $globalsBag->set('translate_document_categories', true);
    $globalsBag->set('translate_appt_categories', true);
    $globalsBag->set('timeout', 7200);
    $openemr_name = 'OpenEMR';
    $css_header = "$web_root/public/themes/style_default.css";
    $globalsBag->set('openemr_name', $openemr_name);
    $globalsBag->set('css_header', $css_header);
    $compact_header = "$web_root/public/themes/style_default.css";
    $globalsBag->set('compact_header', $compact_header);
    $globalsBag->set('schedule_start', 8);
    $globalsBag->set('schedule_end', 17);
    $globalsBag->set('calendar_interval', 15);
    $globalsBag->set('phone_country_code', '1');
    $globalsBag->set('disable_non_default_groups', true);
    $globalsBag->set('ippf_specific', false);
}

// Migrated this to populate after the standard globals in order to support globals that require
//  more security.
require_once($globalsBag->getString('OE_SITE_DIR') . "/config.php");

// Resolve server globals (use the manual override if set already in globals)
if (empty($globalsBag->getString('site_addr_oath'))) {
    $globalsBag->set('site_addr_oath', $ResolveServerHost());
}
if (empty($globalsBag->getString('qualified_site_addr'))) {
    $globalsBag->set(
        'qualified_site_addr',
        rtrim($globalsBag->getString('site_addr_oath') . trim($globalsBag->getString('webroot')), "/")
    );
}

// Need to utilize a session since library/sql.inc.php is established before there are any globals established yet.
//  This means that the first time, it will be skipped even if the global is turned on. However,
//  after that it will then be turned on via the session.
// Also important to note that changes to this global setting will not take effect during the same
//  session (ie. user needs to logout) since not worth it to use resources to open session and write to it
//  for every call to interface/globals.php .
// Only persist to session on writable requests; read-only requests use the
// value already stored in the session from a previous writable request.
if (!$read_only) {
    $session->set("enable_database_connection_pooling", $globalsBag->getBoolean("enable_database_connection_pooling", false));
}

// If >0 this will enforce a separate PHP session for each top-level
// browser window.  You must log in separately for each.  This is not
// thoroughly tested yet and some browsers might have trouble with it,
// so make it 0 if you must.  Alternatively, you can set it to 2 to be
// notified when the session ID changes.
$globalsBag->set('restore_sessions', 1); // 0=no, 1=yes, 2=yes+debug

// Theme definition.  All this stuff should be moved to CSS.
//
$top_bg_line = ' bgcolor="#dddddd" ';
$globalsStyle = $globalsBag->get('style', []);
$globalsStyle['BGCOLOR2'] = "#dddddd";
$globalsStyle['BGCOLOR1'] = "#cccccc";
$globalsBag->set('style', $globalsStyle);
$logocode = "<img class='img-responsive' src='" . $GLOBALS['OE_SITE_WEBROOT'] . "/images/login_logo.gif' />";
// optimal size for the tiny logo is height 43 width 86 px
// inside the open emr they will be auto reduced
$tinylogocode1 = "<img class='img-responsive d-block mx-auto' src='" . $GLOBALS['OE_SITE_WEBROOT'] . "/images/logo_1.png'>";
$tinylogocode2 = "<img class='img-responsive d-block mx-auto' src='" . $GLOBALS['OE_SITE_WEBROOT'] . "/images/logo_2.png'>";
$globalsBag->set('logocode', $logocode);
$globalsBag->set('tinylogocode1', $tinylogocode1);
$globalsBag->set('tinylogocode2', $tinylogocode2);

// The height in pixels of the Title bar:
$globalsBag->set('titleBarHeight', 50);

// The assistant word, MORE printed next to titles that can be clicked:
//   Note this label gets translated here via the xl function
//    -if you don't want it translated, then strip the xl function away
$tmore = xl('(More)');
// The assistant word, BACK printed next to titles that return to previous screens:
//   Note this label gets translated here via the xl function
//    -if you don't want it translated, then strip the xl function away
$tback = xl('(Back)');
$globalsBag->set('tmore', $tmore);
$globalsBag->set('tback', $tback);

$srcdir = $globalsBag->getString('srcdir');
$login_screen = $globalsBag->getString('login_screen');
$globalsBag->set('backpic', $backpic ?? '');

// 1 = send email message to given id for Emergency Login user activation,
// else 0.
$globalsBag->set('Emergency_Login_email', $globalsBag->getString('Emergency_Login_email_id') ? 1 : 0);

// Include the authentication module code here, but the rule is
// if the file has the word "login" in the source code file name,
// don't include the authentication module - we do this to avoid
// include loops.

// EMAIL SETTINGS
$globalsBag->set('SMTP_Auth', !empty($globalsBag->getString('SMTP_USER')));

if (($ignoreAuth_onsite_portal === true) && ($globalsBag->getInt('portal_onsite_two_enable', 0) === 1)) {
    $ignoreAuth = true;
}

// This is the background color to apply to form fields that are searchable.
// Currently it is applicable only to the "Search or Add Patient" form.
$globalsBag->set('layout_search_color', '#ff9919');

// Use PHP's temporary directory. Set it with sys_temp_dir in php.ini or the
// TMPDIR environment variable (TMP or TEMP on Windows).
$globalsBag->set('temporary_files_dir', rtrim(sys_get_temp_dir(), '/'));

// User PHP debug reporting mode.
// Default behavior intentionally respects php.ini / server runtime error_reporting.
// Note: user_debug is reserved for setup/JS console behavior and is not used here.
$userPhpDebug = $globalsBag->getInt('user_php_debug', 0);

switch ($userPhpDebug) {
    case 2:
        // Log PHP application errors only.
        // Start with the current server/runtime mask and remove warnings, notices,
        // deprecated, strict, and user-level noise.
        error_reporting(
            error_reporting()
            & ~E_WARNING
            & ~E_NOTICE
            & ~E_USER_WARNING
            & ~E_USER_NOTICE
            & ~E_DEPRECATED
            & ~E_USER_DEPRECATED
        );
        // PHP prints the fatal errors that ErrorHandler hands back to it when
        // display_errors is on in php.ini. This setting is for the log only.
        ini_set('display_errors', '0');
        break;
    case 3:
        // Log PHP application errors and warnings only.
        // Start with the current server/runtime mask and remove notices,
        // deprecated, and user-level notice/deprecated noise.
        error_reporting(
            error_reporting()
            & ~E_NOTICE
            & ~E_USER_NOTICE
            & ~E_DEPRECATED
            & ~E_USER_DEPRECATED
        );
        // As above, keep fatal errors off the page.
        ini_set('display_errors', '0');
        break;
    case 0:
    default:
        // Respect php.ini/server defaults.
        // Do not alter error_reporting.
        break;
}

// Re-set the local variables that aren't in $GLOBALS
$globalsBag->set('webserver_root', $webserver_root);
$globalsBag->set('web_root', $web_root);
$globalsBag->set('restRequest', $restRequest);
$globalsBag->set('eventDispatcher', $eventDispatcher ?? null);

/**
 * Marker constant indicating globals.php has fully loaded.
 * Used by include files to guard against direct HTTP access.
 */
const OPENEMR_GLOBALS_LOADED = true;

// Core event subscribers: always-on behaviour, registered in src/Core/CoreEventSubscribers.php.
$coreDispatcher = $globalsBag->getKernel()->getEventDispatcher();
(new CoreEventSubscribers())->register($coreDispatcher);
// Layout statements are always on, so they register with the other core listeners.
Bootstrap::instantiate($coreDispatcher, $globalsBag->getKernel());

// Module configurations run after OPENEMR_GLOBALS_LOADED is defined, so module classes with direct-access
// guards autoload without tripping them, and before auth.inc.php, so modules can handle its sign-in events.
// Upgrade fails for versions prior to 4.2.0 since no modules table.
$skipsAuth = in_array($ignoreAuth, [true, 1], true);
$pageHandlesLogin = ($resumesPendingMfaLogin ?? false) === true;
$checkModulesTableExists = PreAuthModuleGate::bootstrapsModules($restRequest, $session, $globalsBag, $skipsAuth, $pageHandlesLogin)
    && QueryUtils::existsTable('modules');

if (!empty($checkModulesTableExists)) {
    $globalsBag->set('baseModDir', "interface/modules/"); // default path of modules
    $globalsBag->set('customModDir', "custom_modules"); // non zend modules
    $globalsBag->set('zendModDir', "zend_modules"); // zend modules

    try {
        // Fill the $code_types and $code_external_tables globals for modules and site code that
        // still read them. Reading them is deprecated since 8.7.0; call CodeTypeRegistry instead.
        // These calls are scheduled for removal no earlier than 8.8.0.
        CodeTypeRegistry::codeTypes();
        CodeTypeRegistry::codeExternalTables();

        // load up the modules system and bootstrap them.
        // This has to be fast, so any modules that tie into the bootstrap must be kept lightweight
        // registering event listeners, etc.
        // TODO: why do we have 3 different directories we need to pass in for the zend dir path. shouldn't zendModDir already have all the paths set up?
        $globalsBag->set('modules_application', new ModulesApplication(
            $globalsBag->getKernel(),
            $globalsBag->getString('fileroot'),
            $globalsBag->getString('baseModDir'),
            $globalsBag->getString('zendModDir')
        ));

        // Fill $ct_external_options, deprecated in the same way, only now: the registry keeps the
        // first result, and a module adds its options through ExternalCodesCreatedEvent.
        CodeTypeRegistry::ctExternalOptions();
    } catch (\Throwable $ex) {
        // Access is denied when the current script belongs to a module that may not be used now.
        $denied = $ex instanceof \OpenEMR\Common\Acl\AccessDeniedException;
        http_response_code($denied ? 401 : 500);
        $logger->log($denied ? 'warning' : 'error', $ex->getMessage(), ['exception' => $ex]);
        if (!$skipsAuth && PreAuthModuleGate::isSignOut($restRequest, $pageHandlesLogin)) {
            require_once("$srcdir/auth.inc.php"); // Close the session anyway. This exits.
        }
        exit(1);
    }
}

if (!$ignoreAuth) {
    require_once("$srcdir/auth.inc.php");
    $globalsBag->set('incoming_site_id', $incoming_site_id ?? null);
}

$encounter = EncounterSessionUtil::getEncounter();

$pid = PatientSessionUtil::getPid();
$userauthorized = PatientSessionUtil::getUserAuthorized();
$groupname = in_array($session->get('authProvider'), [null, ''], true) ? 0 : $session->get('authProvider');

// This is crucial for therapy groups and patients mechanisms to work together properly
$attendant_type = ($pid === 0 && $session->has('therapy_group')) ? 'gid' : 'pid';
$therapy_group = ($pid === 0 && $session->has('therapy_group')) ? $session->get('therapy_group') : 0;
$globalsBag->set('encounter', $encounter);
$globalsBag->set('pid', $pid);
$globalsBag->set('userauthorized', $userauthorized);
$globalsBag->set('groupname', $groupname);
$globalsBag->set('attendant_type', $attendant_type);

// Skip HTTP request logging if $skipAuditLog is set (e.g., health checks)
if (!in_array($skipAuditLog ?? false, [true, 1], true)) {
    EventAuditLogger::getInstance()->logHttpRequest();
}

// Preload the language's translations when the translation_preload_cache
// global calls for it (see xlWarmCache()).
xlWarmCache();

return $globalsBag; // if anyone wants to use the global bag they can just use the return value
