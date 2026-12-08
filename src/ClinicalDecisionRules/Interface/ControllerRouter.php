<?php

/**
 * Routes a clinical decision rules request to its controller and action.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squred.com>
 * @author    Jerry Padgett
 * @copyright Copyright (C) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface;

use OpenEMR\ClinicalDecisionRules\Interface\ActionRouter;
use OpenEMR\Common\Acl\AccessDeniedException;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Services\Configuration\ConfigurationChangeNotifier;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Description of OpenEMR\ClinicalDecisionRules\Interface\ControllerRouter
 *
 * @author aron
 */
class ControllerRouter
{
    /**
     * @param ?ConfigurationChangeNotifier $configurationNotifier given to each controller,
     *                                                            so its saves notify listeners
     */
    public function __construct(
        private readonly ?ConfigurationChangeNotifier $configurationNotifier = null,
    ) {
    }

    protected function createActionRouter(BaseController $controller, string $action): ActionRouter
    {
        return new ActionRouter($controller, $action);
    }

    public function shouldSkipAdminAcl(string $controller): bool
    {
        return $controller === 'review' || $controller === 'log';
    }
    /**
     * xxx todo: error handling
     * Route the request to the appropriate controller and action.
     */
    public function route(Request $request): Response
    {
        $actionParam = $request->query->get('action', '');
        $paramParts = explode('!', (string) $actionParam);
        $controller = $paramParts[0];
        $action = $paramParts[1] ?? '';
        // TODO: @adunsulag what ACL if any do we need to review the CDR rule?
        if (!$this->shouldSkipAdminAcl($controller) && !AclMain::aclCheckCore('admin', 'super')) {
            throw new AccessDeniedException("admin", "super", "Invalid ACL access to CDR routes");
        }
        $classFQCN = __NAMESPACE__ . "\\Controller\\Controller" . ucfirst($controller);
        if (!class_exists($classFQCN) || !is_subclass_of($classFQCN, BaseController::class)) {
            throw new NotFoundHttpException("Controller not found: $classFQCN");
        }
        $controllerInstance = new $classFQCN();
        if ($this->configurationNotifier !== null) {
            $controllerInstance->setConfigurationNotifier($this->configurationNotifier);
        }

        $actionRouter = $this->createActionRouter(
            $controllerInstance,
            $action
        );

        return $actionRouter->route($request);
    }
}
