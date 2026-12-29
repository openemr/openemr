<?php

/**
 * Routes admin requests for external clinical decision support interventions
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2024 Discover and Change, Inc. <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\FHIR\SMART\ExternalClinicalDecisionSupport;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfInvalidException;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\FHIR\SMART\ActionUrlBuilder;
use OpenEMR\Services\DecisionSupportInterventionService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Twig\Environment;

class RouteController
{
    const EXTERNAL_CDR_ACTION = "external-cdr";

    const CDR_ACTION_INFO = "cdr-info";

    public function __construct(
        private readonly SessionInterface $session,
        private readonly LoggerInterface $logger,
        private Environment $twig,
        private readonly ActionUrlBuilder $actionUrlBuilder,
        private readonly DecisionSupportInterventionService $dsiService
    ) {
        $this->setTwigEnvironment($twig);
    }

    public function getDecisionsSupportInterventionService()
    {
        return $this->dsiService;
    }

    public function setTwigEnvironment(Environment $twig)
    {
        $this->twig = $twig;
    }

    public function supportsRequest($request): bool
    {
        // make sure the request matches the EXTERNAL_CDR_ACTION route either standalone or as a prefix
        $action = $request->get('action', '');
        return $action === self::EXTERNAL_CDR_ACTION ||
            str_starts_with((string) $action, self::EXTERNAL_CDR_ACTION . '/');
    }

    public function parseRequest(Request $request): array
    {
        $parts = explode("/", (string) $request->query->get('action'));

        $mainAction = $parts[0] ?? null;
        $mainActionChild = $parts[1] ?? null;
        $subAction = $parts[2] ?? null;
        return [
            'mainAction' => $mainAction,
            'mainActionChild' => $mainActionChild,
            'subAction' => $subAction
        ];
    }

    public function dispatch(Request $request)
    {
        // TODO: we could pop off the first part of the action and treat the rest as the main action
        if (!$this->supportsRequest($request)) {
            throw new \InvalidArgumentException("Invalid request");
        }

        // parse the request and extract array values into variables
        // yes I could use extract... but prefer to be explicit
        ['mainAction' => $mainAction
        ,'mainActionChild' => $mainActionChild
        ,'subAction' => $subAction] = $this->parseRequest($request);

        if ($mainActionChild == 'edit') {
            return $this->editAction($request);
        } elseif ($mainActionChild == 'save') {
            return $this->saveAction($request);
        } elseif ($mainActionChild == 'cdr-info') {
            return $this->cdrInfoAction($request);
        }

        return $this->notFoundAction($request);
    }

    public function notFoundAction(Request $request): Response
    {
        $bodyContents = $this->twig->render("interface/smart/admin-client/404.html.twig");
        return new Response($bodyContents, Response::HTTP_NOT_FOUND);
    }

    public function cdrInfoAction(Request $request): Response
    {
        $serviceId = $request->query->get('serviceId', '');
        $csrfToken = $request->query->get('csrf_token', '');

        if (CsrfUtils::verifyCsrfToken($csrfToken, session: $this->session) === false) {
            return $this->notFoundAction($request);
        }
        if (empty(trim((string) $serviceId))) {
            return $this->notFoundAction($request);
        }
        $dsiService = $this->getDecisionsSupportInterventionService();
        $service = $dsiService->getService($serviceId);
        if ($service == null) {
            return $this->notFoundAction($request);
        }

        // certification requirement, show a message on each field if the field is empty that the provider did not provide any information
        foreach ($service->getFields() as $field) {
            if (empty($field['value'])) {
                $service->setFieldValue($field['name'], xl("This DSI provider did not provide any information for this field"));
            }
        }

        $params = $this->getRootParams();
        $params['showEditLink'] = AclMain::aclCheckCore("admin", "super");
        if ($params['showEditLink']) {
            $params['serviceReference'] = $this->actionUrlBuilder->clientReference($service->getId());
        }
        $params['nav']['subtitle'] = $service->getName();
        $params['service'] = $service;
        $bodyContents = $this->twig->render("interface/smart/admin-client/external-cdr-info.html.twig", $params);
        return new Response($bodyContents);
    }

    public function editAction(Request $request)
    {
        ['subAction' => $reference] = $this->parseRequest($request);
        $serviceId = is_string($reference) ? $this->actionUrlBuilder->resolveClientReference($reference) : null;
        if ($serviceId === null || $serviceId === '') {
            return $this->notFoundAction($request);
        }
        $params = $this->getRootParams();
        $dsiService = $this->getDecisionsSupportInterventionService();
        $service = $dsiService->getService($serviceId);
        if ($service == null) {
            return $this->notFoundAction($request);
        }
        $status = $request->query->get('status', '');
        $saveMessage = "";
        $alertType = "";
        if ($status == 'success') {
            $saveMessage = xl("Save successful");
            $alertType = "success";
        } elseif (!empty($status)) { // everything else is treated as a failure
            $alertType = "danger";
            $saveMessage = xl("Save failed.") . " " . xl("Check the system error logs for more information.");
        }
        $params['nav']['navs'] = [];
        // only admin users can edit the attributes.
        $params['smartAppEdit'] = $this->actionUrlBuilder->buildUrl(['edit', $service->getClient()->getIdentifier()], ['fragment' => 'services']);
        $params['clientListUrl'] = $this->actionUrlBuilder->buildUrl([self::EXTERNAL_CDR_ACTION, 'list']);
        $params['alertType'] = $alertType;
        $params['saveMessage'] = $saveMessage;
        $params['service'] = $service;
        $params['saveAction'] = $this->actionUrlBuilder->buildUrl([self::EXTERNAL_CDR_ACTION, 'save', $this->actionUrlBuilder->clientReference($service->getClient()->getIdentifier())]);
        $params['disableClientUrl'] = $this->actionUrlBuilder->buildUrl([self::EXTERNAL_CDR_ACTION, 'disable', $this->actionUrlBuilder->clientReference($service->getClient()->getIdentifier())]);
        $params['enableClientUrl'] = $this->actionUrlBuilder->buildUrl([self::EXTERNAL_CDR_ACTION, 'enable', $this->actionUrlBuilder->clientReference($service->getClient()->getIdentifier())]);
        $params['predictiveDSIListID'] = DecisionSupportInterventionService::LIST_ID_PREDICTIVE_DSI;
        $params['evidenceDSIListID'] = DecisionSupportInterventionService::LIST_ID_EVIDENCE_DSI;
        $bodyContents = $this->twig->render("interface/smart/admin-client/external-cdr-edit.html.twig", $params);
        return new Response($bodyContents);
    }

    public function getRootParams(): array
    {
        return [
            'nav' => [
                'title' => xl('Decision Support Intervention Service'),
                'navs' => [
                    ['title' => xl('Smart Apps'), 'url' => $this->actionUrlBuilder->buildUrl('')]
                ]
            ]
        ];
    }

    private function saveAction(Request $request): Response
    {
        // TODO: @adunsulag need to handle CSRF token in save action
        ['subAction' => $reference] = $this->parseRequest($request);
        $serviceId = is_string($reference) ? $this->actionUrlBuilder->resolveClientReference($reference) : null;
        if ($serviceId === null || $serviceId === '') {
            return $this->notFoundAction($request);
        }
        $csrfToken = $request->request->get('_token', '');
        if (!CsrfUtils::verifyCsrfToken($csrfToken, $this->session)) {
            throw new CsrfInvalidException(xlt('Authentication Error'));
        }

        $dsiService = $this->getDecisionsSupportInterventionService();
        $service = $dsiService->getService($serviceId);

        if ($service == null) {
            return $this->notFoundAction($request);
        }

        $fields = $service->getFields();
        foreach ($fields as $field) {
            $fieldName = (string) $field['name'];
            $value = $request->request->get($fieldName, '');
            $service->setFieldValue($fieldName, $value);
        }
        try {
            $fields = $service->getFields();
            if ($service->getType() == PredictiveDSIServiceEntity::TYPE) {
                $dsiService->updatePredictiveDSIAttributes($service->getId(), $this->session->get('authUserID'), $fields);
            } else {
                $dsiService->updateEvidenceDSIAttributes($service->getId(), $this->session->get('authUserID'), $fields);
            }
            $status = "success";
        } catch (\Throwable $e) {
            $this->logger->error("Error saving service", ['exception' => $e]);
            $status = "failed";
        }

        $saveResponseUrl = $this->actionUrlBuilder->buildUrl(
            [
                self::EXTERNAL_CDR_ACTION,
                'edit',
                $this->actionUrlBuilder->clientReference($service->getId()),
            ],
            ['queryParams' => ['status' => $status]]
        );
        return new Response("", Response::HTTP_FOUND, ['Location' => $saveResponseUrl]);
    }
}
