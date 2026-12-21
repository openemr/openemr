<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface;

use OpenEMR\ClinicalDecisionRules\Interface\ActionRouter;
use OpenEMR\Common\Acl\AccessDeniedException;
use OpenEMR\Common\Acl\AclMain;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @author aron
 */
class ControllerRouter
{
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
        $controller = $paramParts[0] ?? '';
        $action = $paramParts[1] ?? '';
        // TODO: @adunsulag what ACL if any do we need to review the CDR rule?
        if (!$this->shouldSkipAdminAcl($controller) && !AclMain::aclCheckCore('admin', 'super')) {
            throw new AccessDeniedException("admin", "super", "Invalid ACL access to CDR routes");
        }
        $classFQCN = __NAMESPACE__ . "\\Controller\\Controller" . ucfirst($controller);
        if (!class_exists($classFQCN)) {
            throw new NotFoundHttpException("Controller not found: $classFQCN");
        }
        $controllerInstance = new $classFQCN();

        $actionRouter = $this->createActionRouter(
            $controllerInstance,
            $action
        );

        return $actionRouter->route($request);
    }
}
