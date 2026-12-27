<?php

/**
 * Useful globals class for Rest
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018-2020 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2024 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\RestControllers\Config;

use OpenEMR\BC\Deprecation;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedException;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\Config\ServerConfig;
use OpenEMR\RestControllers\Authorization\RestApiAclPermissionChecker;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * @deprecated since 8.7.0; nothing in OpenEMR uses it. Each method names its replacement, if any.
 *             Scheduled for removal no earlier than 8.8.0.
 */
class RestConfig
{
    /** @var routemap is an array of patterns and routes */
    public static $ROUTE_MAP;

    /** @var fhir routemap is an  of patterns and routes */
    public static $FHIR_ROUTE_MAP;

    /** @var portal routemap is an  of patterns and routes */
    public static $PORTAL_ROUTE_MAP;

    /** @var app root is the root directory of the application */
    public static $APP_ROOT;

    /** @var root url of the application */
    public static $ROOT_URL;
    // you can guess what the rest are!
    public static $VENDOR_DIR;
    public static $SITE;
    public static $apisBaseFullUrl;
    public static $webserver_root;
    public static $web_root;
    public static $server_document_root;
    public static $publicKey;
    private static $INSTANCE;
    private static bool $IS_INITIALIZED = false;
    private static bool $notRestCall = false;

    /** prevents external construction */
    private function __construct()
    {
    }

    /**
     * @deprecated since 8.7.0; nothing replaces it. Scheduled for removal no earlier than 8.8.0.
     */
    public static function GetInstance(): self
    {
        Deprecation::emit('RestConfig::GetInstance() is deprecated; nothing replaces it.');
        self::initialize();

        if (!self::$INSTANCE instanceof self) {
            self::$INSTANCE = new self();
        }

        return self::$INSTANCE;
    }

    /**
     * @deprecated since 8.7.0; nothing replaces it. Scheduled for removal no earlier than 8.8.0.
     */
    public static function Init(): void
    {
        Deprecation::emit('RestConfig::Init() is deprecated; nothing replaces it.');
        self::initialize();
    }

    private static function initialize(): void
    {
        if (self::$IS_INITIALIZED) {
            return;
        }
        // The busy stuff.
        self::setPaths();
        self::setSiteFromEndpoint();
        $serverConfig = new ServerConfig();
        $serverConfig->setWebServerRoot(self::$webserver_root);
        $serverConfig->setSiteId(self::$SITE);
        self::$ROOT_URL = self::$web_root . "/apis";
        self::$VENDOR_DIR = self::$webserver_root . "/vendor";
        self::$publicKey = $serverConfig->getPublicRestKey();
        self::$IS_INITIALIZED = true;
    }

    /**
     * Basic paths when GLOBALS are not yet available.
     */
    private static function SetPaths(): void
    {
        $isWindows = (stripos(PHP_OS_FAMILY, 'WIN') === 0);
        // careful if moving this class to modify where's root.
        self::$webserver_root = __DIR__;
        if ($isWindows) {
            // convert windows path separators
            self::$webserver_root = str_replace("\\", "/", self::$webserver_root);
        }
        // Collect the apache server document root (and convert to windows slashes, if needed)
        self::$server_document_root = realpath($_SERVER['DOCUMENT_ROOT']);
        if ($isWindows) {
            // convert windows path separators
            self::$server_document_root = str_replace("\\", "/", self::$server_document_root);
        }
        self::$web_root = substr(self::$webserver_root, strspn(self::$webserver_root ^ self::$server_document_root, "\0"));
        // Ensure web_root starts with a path separator
        if (preg_match("/^[^\/]/", self::$web_root)) {
            self::$web_root = "/" . self::$web_root;
        }
        // Will need these occasionally. sql init comes to mind!
        OEGlobalsBag::getInstance()->set('rootdir', self::$web_root . "/interface");
        // Absolute path to the source code include and headers file directory (Full path):
        OEGlobalsBag::getInstance()->set('srcdir', self::$webserver_root . "/library");
        // Absolute path to the location of documentroot directory for use with include statements:
        OEGlobalsBag::getInstance()->set('fileroot', self::$webserver_root);
        // Absolute path to the location of interface directory for use with include statements:
        OEGlobalsBag::getInstance()->set('incdir', self::$webserver_root . "/interface");
        // Absolute path to the location of documentroot directory for use with include statements:
        OEGlobalsBag::getInstance()->set('webroot', self::$web_root);
        // Static assets directory, relative to the webserver root.
        OEGlobalsBag::getInstance()->set('assets_static_relative', self::$web_root . "/public/assets");
        // Relative themes directory, relative to the webserver root.
        OEGlobalsBag::getInstance()->set('themes_static_relative', self::$web_root . "/public/themes");
        // Relative images directory, relative to the webserver root.
        OEGlobalsBag::getInstance()->set('images_static_relative', self::$web_root . "/public/images");
        // Static images directory, absolute to the webserver root.
        OEGlobalsBag::getInstance()->set('images_static_absolute', self::$webserver_root . "/public/images");
        // Composer vendor directory, absolute to the webserver root.
        OEGlobalsBag::getInstance()->set('vendor_dir', self::$webserver_root . "/vendor");
    }

    private static function setSiteFromEndpoint(): void
    {
        // Get site from endpoint if available. Unsure about this though!
        // Will fail during sql init otherwise.
        $endPointParts = self::parseEndPoint(self::getRequestEndPoint());
        if (count($endPointParts) > 1) {
            $site_id = $endPointParts[0] ?? '';
            if ($site_id) {
                self::$SITE = $site_id;
            }
        }
    }

    /**
     * Emits no runtime notice because Init() and GetInstance() call it and emit their own.
     *
     * @deprecated since 8.7.0; nothing replaces it. Scheduled for removal no earlier than 8.8.0.
     */
    public static function parseEndPoint($resource): array
    {
        if ($resource[0] === '/') {
            $resource = substr((string) $resource, 1);
        }
        return explode('/', (string) $resource);
    }

    /**
     * Emits no runtime notice because Init() and GetInstance() call it and emit their own.
     *
     * @deprecated since 8.7.0; nothing replaces it. Scheduled for removal no earlier than 8.8.0.
     */
    public static function getRequestEndPoint(): string
    {
        $resource = null;
        if (!empty($_REQUEST['_REWRITE_COMMAND'])) {
            $resource = "/" . $_REQUEST['_REWRITE_COMMAND'];
        } elseif (!empty($_SERVER['REDIRECT_QUERY_STRING'])) {
            $resource = str_replace('_REWRITE_COMMAND=', '/', $_SERVER['REDIRECT_QUERY_STRING']);
        } else {
            if (!empty($_SERVER['REQUEST_URI'])) {
                if (strpos((string) $_SERVER['REQUEST_URI'], '?') > 0) {
                    $resource = strstr((string) $_SERVER['REQUEST_URI'], '?', true);
                } else {
                    $resource = str_replace(self::$ROOT_URL ?? '', '', $_SERVER['REQUEST_URI']);
                }
            }
        }

        return $resource;
    }

    /**
     * @deprecated since 8.7.0; use RestApiAclPermissionChecker::getInstance()->check() instead.
     *             Scheduled for removal no earlier than 8.8.0.
     * @param string $section
     * @param string $value
     * @param string|list<string>|null $aclPermission null acts like the default, as it did before
     */
    public static function request_authorization_check(HttpRestRequest $request, $section, $value, $aclPermission = ''): void
    {
        Deprecation::emit('RestConfig::request_authorization_check() is deprecated; use RestApiAclPermissionChecker::getInstance()->check().');
        if (self::$notRestCall) {
            // Keep the old exit-on-deny behavior for callers of setNotRestCall()
            self::authorization_check($section, $value, $request->getSession()->get('authUser'), $aclPermission);
            return;
        }
        RestApiAclPermissionChecker::getInstance()->check($request, $section, $value, $aclPermission ?? '');
    }

    /**
     * @deprecated since 8.7.0; to check the request's user, use RestApiAclPermissionChecker::getInstance()->check().
     *             To check another user, call AclMain::aclCheckCore() and deny when it returns false.
     *             Scheduled for removal no earlier than 8.8.0.
     */
    public static function authorization_check($section, $value, $user = '', $aclPermission = ''): void
    {
        Deprecation::emit('RestConfig::authorization_check() is deprecated; use RestApiAclPermissionChecker::getInstance()->check() for the request user, or AclMain::aclCheckCore() for another user and deny on false.');
        $result = AclMain::aclCheckCore($section, $value, $user, $aclPermission);
        if (!$result) {
            if (self::$notRestCall) {
                exit(); // not sure why we exit here, but this is how it was before
            }
            throw new AccessDeniedHttpException("Organization policy does not have permit access resource");
        }
    }

    /**
     * Pass only $scopeType for a scope like 'openid', or all three for 'user/Organization.write'.
     *
     * @deprecated since 8.7.0; call HttpRestRequest::requestHasScopeEntity() and deny when it returns false.
     *             It accepts constrained grants, so code that cannot filter by the grant's constraints
     *             should call requestHasUnconstrainedScopeEntity() instead. Scheduled for removal no earlier than 8.8.0.
     */
    public static function scope_check($scopeType, $resource = null, $permission = null): void
    {
        Deprecation::emit('RestConfig::scope_check() is deprecated; call HttpRestRequest::requestHasScopeEntity() (or requestHasUnconstrainedScopeEntity()) and deny on false.');
        if (!empty(OEGlobalsBag::getInstance()->get('oauth_scopes'))) {
            // Need to ensure has scope
            if (empty($resource)) {
                // Simply check to see if $scopeType is an allowed scope
                $scope = $scopeType;
            } else {
                // Resource scope check
                $scope = $scopeType . '/' . $resource . '.' . $permission;
            }
            if (!in_array($scope, OEGlobalsBag::getInstance()->get('oauth_scopes'))) {
                ServiceContainer::getLogger()->debug("RestConfig::scope_check scope not in access token", ['scope' => $scope, 'scopes_granted' => OEGlobalsBag::getInstance()->get('oauth_scopes')]);
                throw new AccessDeniedException($scope, '', 'You do not have permission to access this resource');
            }
        } else {
            ServiceContainer::getLogger()->error("RestConfig::scope_check global scope array is empty");
            throw new HttpException(Response::HTTP_UNAUTHORIZED, 'Unauthorized Access');
        }
    }

    /**
     * @deprecated since 8.7.0; nothing replaces it. Scheduled for removal no earlier than 8.8.0.
     */
    public static function setNotRestCall(): void
    {
        Deprecation::emit('RestConfig::setNotRestCall() is deprecated; nothing replaces it.');
        self::$notRestCall = true;
    }

    /**
     * @deprecated since 8.7.0; nothing replaces it. Scheduled for removal no earlier than 8.8.0.
     */
    public static function is_fhir_request($resource): bool
    {
        Deprecation::emit('RestConfig::is_fhir_request() is deprecated; nothing replaces it.');
        return str_contains((string) $resource, "/fhir/");
    }

    /**
     * @deprecated since 8.7.0; nothing replaces it. Scheduled for removal no earlier than 8.8.0.
     */
    public static function is_portal_request($resource): bool
    {
        Deprecation::emit('RestConfig::is_portal_request() is deprecated; nothing replaces it.');
        return str_contains((string) $resource, "/portal/");
    }

    /**
     * @deprecated since 8.7.0; nothing replaces it. Scheduled for removal no earlier than 8.8.0.
     */
    public static function is_api_request($resource): bool
    {
        Deprecation::emit('RestConfig::is_api_request() is deprecated; nothing replaces it.');
        return str_contains((string) $resource, "/api/");
    }

    /** prevents external cloning */
    private function __clone()
    {
    }
}
