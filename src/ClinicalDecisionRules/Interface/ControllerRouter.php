<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface;

use OpenEMR\ClinicalDecisionRules\Interface\ActionRouter;
use OpenEMR\Common\Acl\AccessDeniedException;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfInvalidException;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @author aron
 */
class ControllerRouter
{
    /**
     * Actions that change data, keyed by controller, all in lower case.
     *
     * @var array<string, list<string>>
     */
    private const WRITE_ACTIONS = [
        'ajax' => ['commitchanges', 'deleteplan', 'toggleplanstatus'],
        'alerts' => ['submitactmgr'],
        'edit' => [
            'delete_action',
            'delete_filter',
            'delete_target',
            'submit_action',
            'submit_criteria',
            'submit_intervals',
            'submit_summary',
        ],
    ];

    /** Header that carries the form token on AJAX requests. */
    private const TOKEN_HEADER = 'X-CSRF-Token';

    public function __construct(private readonly ?SessionInterface $session = null)
    {
    }

    protected function createActionRouter(BaseController $controller, string $action): ActionRouter
    {
        return new ActionRouter($controller, $action);
    }

    public function shouldSkipAdminAcl(string $controller): bool
    {
        return $controller === 'review' || $controller === 'log';
    }

    public function isWriteAction(string $controller, string $action): bool
    {
        // Match the way ActionRouter::methodFor() resolves the method: without
        // regard to case, and ignoring underscores.
        $method = strtolower(ActionRouter::methodFor($action));
        foreach (self::WRITE_ACTIONS[strtolower($controller)] ?? [] as $writeAction) {
            if (strtolower(ActionRouter::methodFor($writeAction)) === $method) {
                return true;
            }
        }
        return false;
    }

    /**
     * A write must be a POST that carries the session's form token, in the
     * csrf_token_form field or, for AJAX, in the TOKEN_HEADER header.
     */
    public function hasValidFormToken(Request $request, SessionInterface $session): bool
    {
        if (!$request->isMethod('POST')) {
            return false;
        }
        $token = $request->request->all()['csrf_token_form'] ?? $request->headers->get(self::TOKEN_HEADER);
        return is_string($token) && CsrfUtils::verifyCsrfToken($token, $session);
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
        if ($this->isWriteAction($controller, $action)) {
            $session = $this->session ?? SessionWrapperFactory::getInstance()->getActiveSession();
            if (!$this->hasValidFormToken($request, $session)) {
                throw new CsrfInvalidException('CSRF token validation failed');
            }
        }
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
