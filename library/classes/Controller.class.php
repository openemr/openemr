<?php

/**
 * Controller Class.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR contributors
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @author    Stephen Waite <stephen.waite@open-emr.org>
 * @copyright Copyright (c) OpenEMR contributors
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@open-emr.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Core;

use OpenEMR\BC\Deprecation;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Billing\InsuranceCompanyController;
use OpenEMR\Billing\InsuranceNumbersController;
use OpenEMR\Billing\X12PartnerController;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Http\RequestTerminator;
use OpenEMR\Core\ControllerActionArguments;
use OpenEMR\Core\ControllerInterface;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Categories\DocumentCategoryController;
use OpenEMR\Documents\DocumentController;
use OpenEMR\Hl7\Hl7Controller;
use OpenEMR\Patient\PatientFinderController;
use OpenEMR\Rx\PharmacyController;
use OpenEMR\Rx\PrescriptionController;
use OpenEMR\Services\Storage\CacheDirectory;
use Smarty;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment as TwigEnvironment;

// TODO: @adunsulag move these into src/
class Controller extends Smarty implements ControllerInterface
{
    /**
     * Valid controller names mapped to the name each controller file is built
     * from: controllers/C_<name>.class.php. CONTROLLER_CLASSES names the class.
     *
     * TODO: Once controllers move to src/ with PSR-4 autoloading, this can be
     * replaced by checking class_exists() and instanceof ControllerInterface.
     */
    private const VALID_CONTROLLERS = [
        'document' => 'Document',
        'document_category' => 'DocumentCategory',
        'hl7' => 'Hl7',
        'insurance_company' => 'InsuranceCompany',
        'insurance_numbers' => 'InsuranceNumbers',
        'patient_finder' => 'PatientFinder',
        'pharmacy' => 'Pharmacy',
        'practice_settings' => 'PracticeSettings',
        'prescription' => 'Prescription',
        'x12_partner' => 'X12Partner',
    ];

    /**
     * The class for each name in VALID_CONTROLLERS.
     */
    private const CONTROLLER_CLASSES = [
        'Document' => DocumentController::class,
        'DocumentCategory' => DocumentCategoryController::class,
        'Hl7' => Hl7Controller::class,
        'InsuranceCompany' => InsuranceCompanyController::class,
        'InsuranceNumbers' => InsuranceNumbersController::class,
        'PatientFinder' => PatientFinderController::class,
        'Pharmacy' => PharmacyController::class,
        'PracticeSettings' => PracticeSettingsController::class,
        'Prescription' => PrescriptionController::class,
        'X12Partner' => X12PartnerController::class,
    ];

    /**
     * ACL requirements for controllers.
     * Maps controller name to [section, value, display_name].
     */
    private const CONTROLLER_ACL_MAP = [
        'document' => ['patients', 'docs', 'Documents'],
        'document_category' => ['admin', 'practice', 'Practice Settings'],
        'hl7' => ['admin', 'practice', 'Practice Settings'],
        'insurance_company' => ['admin', 'practice', 'Practice Settings'],
        'insurance_numbers' => ['admin', 'practice', 'Practice Settings'],
        // patient_finder's only caller is the document-move destination picker
        // (templates/documents/general_view.html), so it requires the same
        // write-level documents ACL as the reassignment it feeds.
        'patient_finder' => ['patients', 'docs', 'Documents', ['write', 'addonly']],
        'pharmacy' => ['admin', 'practice', 'Practice Settings'],
        'practice_settings' => ['admin', 'practice', 'Practice Settings'],
        'prescription' => ['patients', 'rx', 'Prescriptions'],
        'x12_partner' => ['admin', 'practice', 'Practice Settings'],
    ];

    public string $template_mod;
    /**
     * Redeclared from parent to fix incorrect type info
     *
     * @var string|string[]
     */
    protected $template_dir;
    public string $_current_action; // seems to be unneeded in practice
    public bool $_state;
    /** @var array<string, mixed> Query parameters every link() carries */
    public $_args = [];
    protected $form;
    protected TwigEnvironment $twig;

    public function __construct(?TwigEnvironment $twig = null)
    {
         parent::__construct();
         $this->twig = $twig ?? ServiceContainer::getTwig();
         $this->template_mod = "general";
         $this->_current_action = "";
         $this->_state = true;
         $this->setCompileDir((new CacheDirectory())->for('openemr-smarty'));
         $this->setCompileCheck(true);
         $this->setPluginsDir([__DIR__ . "/../smarty/plugins", OEGlobalsBag::getInstance()->getKernel()->getVendorDir() . "/smarty/smarty/libs/plugins"]);
         // Register {$x|text} explicitly so Smarty does not fall back to the
         // deprecated unregistered-function path when escaping for text nodes.
         $this->registerPlugin('modifier', 'text', self::escapeForTextNode(...));
         $this->assign("PROCESS", "true");
         $this->assign("HEADER", "<html><head></head><body>");
         $this->assign("FOOTER", "</body></html>");
         $this->assign("CONTROLLER", "controller.php?");
         $this->assign("CONTROLLER_THIS", "controller.php?" . ($_SERVER['QUERY_STRING'] ?? ''));
         $this->assign('GLOBALS', $GLOBALS);
    }

    public function set_current_action(string $action)
    {
         $this->_current_action = $action;
    }

    public function default_action(): string
    {
         return "<html><body></body></html>";
    }

    public function process_action()
    {
         echo $this->default_action();
    }

    public function populate_object(&$obj): bool
    {
        if (!is_object($obj)) {
            $this->function_argument_error();
        }

        foreach ($_POST as $varname => $var) {
            $varname = preg_replace("/[^A-Za-z0-9_]/", "", (string) $varname);
            $func = "set_" . $varname;
            if ((!(str_starts_with("_", (string) $varname))) && is_callable([$obj,$func])) {
                // echo "c: $func on w: "  . $var . "<br />";

                $obj->{$func}($var, $_POST);
            }
        }

            return true;
    }

    public function function_argument_error(): never
    {
         $body = $this->twig->render("error/" . $this->template_mod . "_function_argument.html.twig");
         (new RequestTerminator())->error(400, $body);
    }

    public function i_once($file)
    {
         return include_once($file);
    }

    /**
     * Check ACL for a controller and deny access if not authorized.
     */
    protected function checkControllerAcl(string $controllerName): void
    {
        if (!isset(self::CONTROLLER_ACL_MAP[$controllerName])) {
            // Fail closed. Every controller reachable through dispatch() must
            // declare an explicit ACL requirement; adding an entry to
            // VALID_CONTROLLERS without a corresponding CONTROLLER_ACL_MAP entry
            // must not silently skip authorization.
            $this->throwAccessDenied(
                "No ACL mapping defined for controller: $controllerName",
                xl('Access Denied')
            );
        }

        [$section, $value, $displayName] = self::CONTROLLER_ACL_MAP[$controllerName];
        $returnValue = self::CONTROLLER_ACL_MAP[$controllerName][3] ?? '';
        if (!AclMain::aclCheckCore($section, $value, '', $returnValue)) {
            $this->throwAccessDenied(
                "ACL check failed for $section/$value: $displayName",
                xl($displayName)
            );
        }
    }

    /**
     * Log/audit an ACL denial and throw an HTTP 403 exception for controller flow.
     */
    protected function throwAccessDenied(
        string $comment,
        string $message,
        string $auditEvent = 'security-access-denied'
    ): never {
        AccessDeniedHelper::logDenial($comment, $auditEvent);
        throw new AccessDeniedHttpException($message);
    }

    /**
     * Legacy routing that extracts controller/action from parameter order.
     *
     * It logs each use since 8.7.0, and a release no earlier than 8.8.0 removes it.
     * URLs should name the route instead: controller=...&action=....
     *
     * @deprecated Use dispatch() instead for order-independent routing.
     * @param non-empty-array<string|int, mixed> $qarray
     */
    public function act(array $qarray): string
    {
        [$controller, $positionalAction] = self::positionalRoute($qarray);

        // Emit first: many actions send a file and exit. The log entry says which link to fix.
        ServiceContainer::getLogger()->warning('Deprecated positional controller.php URL', [
            'controller' => $controller,
            'action' => $positionalAction,
        ]);
        Deprecation::emit('positional controller.php URLs are deprecated; use controller.php?controller=...&action=....');

        // Build params for dispatch()
        $params = ['controller' => $controller, 'action' => $positionalAction];

        // Add remaining params (those not used for positional routing)
        foreach ($qarray as $key => $value) {
            if ($key === $controller || $key === $positionalAction) {
                continue;
            }
            // Rename explicit 'action' to avoid collision with routing action.
            // This preserves the sub-action value (e.g., 'list' in action=list)
            // for sub-controller delegation patterns like practice_settings->pharmacy->list.
            $params[$key === 'action' ? 'sub_action' : $key] = $value;
        }

        return $this->dispatch($params);
    }

    /**
     * Read the route from the first two keys, as positional URLs give it.
     *
     * @param array<string|int, mixed> $query
     * @return array{string, string} controller, action
     */
    private static function positionalRoute(array $query): array
    {
        $keys = array_keys($query);
        return [(string) ($keys[0] ?? ''), (string) ($keys[1] ?? 'default')];
    }

    /**
     * Read the route of the current request, whichever form its URL uses.
     *
     * @return array{string, string} controller, action
     */
    private static function currentRoute(): array
    {
        $query = CurrentRequest::get()->query->all();
        if (!isset($query['controller'])) {
            return self::positionalRoute($query);
        }
        $controller = $query['controller'];
        $action = $query['action'] ?? null;
        return [is_string($controller) ? $controller : '', is_string($action) ? $action : 'default'];
    }

    /**
     * Dispatch to a controller action using explicit 'controller' and 'action' parameters.
     *
     * This method provides order-independent routing and arguments. URLs should use:
     *   controller.php?controller=document&action=view&patient_id=123&doc_id=456
     *
     * @param array<string|int, mixed> $params Query parameters (typically $_GET)
     * @return string Controller output
     */
    public function dispatch(array $params): string
    {
        // Look up controller in whitelist
        $controllerParam = is_string($params['controller'] ?? null) ? $params['controller'] : '';
        if (!isset(self::VALID_CONTROLLERS[$controllerParam])) {
            throw new BadRequestHttpException("Missing or invalid 'controller' parameter");
        }
        $baseName = self::VALID_CONTROLLERS[$controllerParam];
        $className = self::CONTROLLER_CLASSES[$baseName];

        // ACL check
        $this->checkControllerAcl($controllerParam);

        // Handle process flag
        if (isset($params['process'])) {
            unset($_GET['process']);
            unset($params['process']);
            $_POST['process'] = "true";
        }

        // Load controller file
        $controllerFile = OEGlobalsBag::getInstance()->getProjectDir() . "/controllers/C_$baseName.class.php";
        if (!$this->i_once($controllerFile)) {
            throw new NotFoundHttpException("Unable to load controller: $className");
        }

        // Instantiate controller
        $controllerObj = new $className();

        // Build action method name
        $action = is_string($params['action'] ?? null) ? $params['action'] : 'default';
        $actionMethod = "{$action}_action";
        $processMethod = "{$actionMethod}_process";

        $controllerObj->_current_action = $action;

        // Collect remaining params (excluding controller, action, process)
        $reservedParams = ['controller', 'action', 'process'];
        $args = [];
        foreach ($params as $key => $value) {
            if (!in_array($key, $reservedParams, true)) {
                $args[$key] = $value;
            }
        }

        // Call the action method
        $output = "";

        $callMethod = function (string $method, array $arguments) use ($controllerObj): string {
            $result = $controllerObj->{$method}(...$arguments);
            return is_string($result) ? $result : '';
        };

        $isProcessing = ($_POST['process'] ?? '') === 'true';
        $hasProcessMethod = $isProcessing && $this->methodExists($controllerObj, $processMethod);
        $hasActionMethod = $this->methodExists($controllerObj, $actionMethod);

        // Resolve the arguments of both methods before calling either, so a request
        // that is missing one is rejected before the process method writes anything.
        $processArguments = $hasProcessMethod ? ControllerActionArguments::resolve($controllerObj, $processMethod, $args) : [];
        $actionArguments = $hasActionMethod ? ControllerActionArguments::resolve($controllerObj, $actionMethod, $args) : [];

        if ($hasProcessMethod) {
            $output .= $callMethod($processMethod, $processArguments);
            if ($controllerObj->_state === false) {
                return $output;
            }
        }

        if ($hasActionMethod) {
            $output .= $callMethod($actionMethod, $actionArguments);
        } else {
            throw new NotFoundHttpException("Action '$action' does not exist on controller: $className");
        }

        return $output;
    }

    /**
     * Check whether a method genuinely exists on a controller object.
     *
     * Smarty 4's __call makes is_callable() always return true on
     * Smarty-derived objects, so we must also check method_exists().
     */
    private function methodExists(object $controllerObj, string $method): bool
    {
        return method_exists($controllerObj, $method)
            && is_callable([$controllerObj, $method]);
    }

    private static function escapeForTextNode(mixed $value): string
    {
        if (is_string($value) || is_int($value) || is_float($value) || is_bool($value) || $value instanceof \Stringable) {
            return \text((string) $value);
        }
        return '';
    }

    /**
     * Link back to this controller for $action, carrying $this->_args and
     * $params in the query string.
     *
     * When $inlining, the current action, which names a sub-controller, is kept
     * and $action is passed to it as sub_action. The result is URL-encoded, not
     * HTML- or JS-escaped.
     *
     * @param array<string, mixed> $params
     */
    protected function link(string $action = 'default', bool $inlining = false, array $params = []): string
    {
        $path = explode('?', CurrentRequest::get()->server->getString('REQUEST_URI'), 2)[0];
        [$controller, $currentAction] = self::currentRoute();
        $route = $inlining
            ? ['controller' => $controller, 'action' => $currentAction, 'sub_action' => $action]
            : ['controller' => $controller, 'action' => $action];

        return $path . '?' . QueryString::buildUntyped(array_merge($route, $this->_args, $params));
    }

    /**
     * @param string $action
     * @param bool $inlining
     */
    #[\Deprecated('use link(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    protected function _link($action = "default", $inlining = false): string // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        // Callers of the old name append "key=value" to the result, so it still ends in "&".
        return $this->link($action, $inlining) . '&';
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Controller::class, 'Controller');
