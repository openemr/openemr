<?php

/**
 * Sets the chart to a layout instance, then opens or prints it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\LBF;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\LBF\Controller\GenerateController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class OpenForm
{
    private ScreenAccess $access;

    /**
     * @param ScreenAccess|null $access Token and permission checks, or the real ones when omitted.
     */
    public function __construct(?ScreenAccess $access = null)
    {
        $this->access = $access ?? new ScreenAccess();
    }

    public function run(Request $request): void
    {
        if (!$this->access->csrfValid(INPUT_GET)) {
            $this->sendText(xl('Authentication Error'), 401);
            return;
        }

        $query = $request->query->all();
        $pid = Values::asInt($query['pid'] ?? null);
        $instanceId = Values::asInt($query['instance_id'] ?? null);
        $formId = Values::asString($query['form_id'] ?? null);
        $dest = Values::asString($query['dest'] ?? 'form');
        if ($dest !== 'print') {
            $dest = 'form';
        }

        if (
            $pid <= 0
            || $instanceId <= 0
            || !Identifiers::isLayoutId($formId)
            || (!str_starts_with($formId, 'LBF') && !str_starts_with($formId, 'HIS'))
        ) {
            $this->sendText(xlt('Select a patient and form instance.'), 400);
            return;
        }

        $hasNotesAccess = $this->access->allows('admin', 'super')
            || $this->access->allows('encounters', 'notes')
            || $this->access->allows('encounters', 'notes_a');
        if (!$hasNotesAccess) {
            $this->sendText(xlt('Access Denied'), 401);
            return;
        }

        if (!$this->access->allows('admin', 'super')) {
            $layoutRule = GenerateController::categoryRule((new LayoutCatalog())->acoSpec($formId));
            $layoutAllowed = $layoutRule === null || (is_array($layoutRule) && $this->access->allows($layoutRule['section'], $layoutRule['value']));
            $registryRow = QueryUtils::querySingleRow('SELECT aco_spec FROM registry WHERE directory = ?', [$formId]);
            $registrySpec = is_array($registryRow) && is_string($registryRow['aco_spec'] ?? null) ? $registryRow['aco_spec'] : '';
            $registryRule = GenerateController::categoryRule($registrySpec);
            $registryAllowed = $registryRule === null || (is_array($registryRule) && $this->access->allows($registryRule['section'], $registryRule['value']));
            if (!$layoutAllowed || !$registryAllowed) {
                $this->sendText(xlt('Access Denied'), 401);
                return;
            }
        }

        $reader = new LbfReader();
        $row = $reader->instanceRow($instanceId, $formId);
        if ($row === null || Values::rowInt($row, 'pid') !== $pid) {
            $this->sendText(xlt('Form instance not found.'), 404);
            return;
        }

        $encounter = Values::rowInt($row, 'encounter');
        if ($encounter <= 0 || !$reader->encounterOwnedBy($pid, $encounter)) {
            $this->sendText(xlt('Form instance not found.'), 404);
            return;
        }

        $policy = $reader->encounterPolicy($pid, $encounter);
        if (!is_array($policy) || !self::mayOpenEncounter($policy)) {
            $this->sendText(xlt('Form instance not found.'), 404);
            return;
        }

        $webroot = OEGlobalsBag::getInstance()->getWebRoot();
        if ($dest === 'print') {
            $url = $webroot . '/interface/forms/LBF/printable.php?' . http_build_query([
                'formname' => $formId,
                'formid' => $instanceId,
                'patientid' => $pid,
                'visitid' => $encounter,
            ], '', '&', PHP_QUERY_RFC3986);
            (new RedirectResponse($url, Response::HTTP_FOUND))->send();
            return;
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $token = '';
        try {
            $token = CsrfUtils::collectCsrfToken($session);
        } catch (\RuntimeException) {
            $token = '';
        }
        $url = $webroot . '/interface/patient_file/encounter/encounter_top.php?' . http_build_query([
            'set_encounter' => (string) $encounter,
            'set_pid' => (string) $pid,
            'csrf_token_form' => $token,
        ], '', '&', PHP_QUERY_RFC3986);
        (new RedirectResponse($url, Response::HTTP_FOUND))->send();
    }

    /**
     * Same encounter rule as the generate screen: own notes, sensitivity, and category.
     *
     * @param array<string, mixed> $policy
     */
    public static function mayOpenEncounter(array $policy): bool
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $authUser = Values::asString($session->get('authUser'));
        $sensitivity = Values::asString($policy['sensitivity'] ?? '');
        $sensitivityAllowed = $sensitivity === '' || AclMain::aclCheckCore('sensitivities', $sensitivity);
        $categorySpec = '';
        $categoryPermitted = false;
        $pcCatId = Values::asInt($policy['pc_catid'] ?? 0);
        if ($pcCatId > 0) {
            $spec = AclMain::fetchPostCalendarCategoryACO($pcCatId);
            if (is_string($spec)) {
                $rule = GenerateController::categoryRule($spec);
                if ($rule === false) {
                    $categorySpec = $spec;
                } elseif (is_array($rule)) {
                    $categorySpec = $spec;
                    $categoryPermitted = AclMain::aclCheckCore($rule['section'], $rule['value']);
                }
            }
        }

        return self::mayOpen(
            AclMain::aclCheckCore('encounters', 'notes_a'),
            AclMain::aclCheckCore('encounters', 'notes'),
            Values::asString($policy['encounter_user'] ?? ''),
            $authUser,
            $sensitivityAllowed,
            $categorySpec,
            $categoryPermitted,
        );
    }

    /**
     * Own-encounter notes do not open someone else's chart, and a category rule still applies.
     */
    public static function mayOpen(
        bool $notesAny,
        bool $notesOwn,
        string $encounterUser,
        string $authUser,
        bool $sensitivityAllowed,
        string $categorySpec,
        bool $categoryPermitted,
    ): bool {
        return GenerateController::encounterVisible(
            $notesAny,
            $notesOwn,
            $encounterUser,
            $authUser,
            $sensitivityAllowed,
        ) && GenerateController::categorySpecAllows($categorySpec, $categoryPermitted);
    }

    /**
     * Send a short message with an HTTP status.
     */
    private function sendText(string $text, int $status): void
    {
        (new Response($text, $status))->send();
    }
}
