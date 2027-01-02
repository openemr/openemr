<?php

/**
 * Treatment Intervention Preference Dashboard Card
 *
 * @package   OpenEMR
 * @link      https://www.openemr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Patient\Cards;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\Summary\Card\CardModel;
use OpenEMR\Events\Patient\Summary\Card\RenderEvent;
use OpenEMR\Services\Globals\UserSettingsService;
use OpenEMR\Services\TreatmentInterventionPreferenceService;
use Symfony\Component\HttpFoundation\Request;

class TreatmentPreferenceViewCard extends CardModel
{
    private const TEMPLATE_FILE = 'patient/card/preference_card_inline.html.twig';
    private const CARD_ID_EXPAND = 'treatmentpref_ps_expand';
    private const CARD_ID = 'card_treatment_preferences';

    private readonly TreatmentInterventionPreferenceService $service;

    /** @var string|null */
    private $flashMessage;

    private bool $flashIsError = false;

    /**
     * @param int $pid
     */
    public function __construct(private $pid, private readonly Request $request, array $opts = [])
    {
        $opts = $this->setupOpts($opts);
        parent::__construct($opts);
        $this->service = new TreatmentInterventionPreferenceService();
    }

    private function setupOpts(array $opts): array
    {
        $initiallyCollapsed = $this->getUserCardSetting(self::CARD_ID_EXPAND) == 0;
        $authCheck = AclMain::aclCheckCore('patients', 'demo', '', 'write');

        return [
            'auth' => ['patients', 'demo'],
            'initiallyCollapsed' => $initiallyCollapsed,
            'add' => true,
            'edit' => false,
            'collapse' => true,
            'templateFile' => self::TEMPLATE_FILE,
            'identifier' => self::CARD_ID,
            'title' => xl('Treatment Intervention Preferences'),
            'templateVariables' => [
                'title' => xl('Treatment Intervention Preferences'),
                'id' => self::CARD_ID_EXPAND,
                'btnLabel' => "Edit",
                // card_base emits this as an inline `onclick`; a `javascript:`
                // href would be stripped by |safe_href. The click itself is
                // handled by the delegated `.js-card-toggle-edit` listener in
                // the card template, which already calls preventDefault() —
                // this only keeps the `#` href from jumping the page if that
                // listener stops running.
                'btnLink' => 'event.preventDefault();',
                'linkMethod' => 'javascript',
                'initiallyCollapsed' => $initiallyCollapsed,
                'auth' => $authCheck
            ]
        ];
    }

    private function getUserCardSetting(string $settingName)
    {
        return UserSettingsService::getUserSetting($settingName);
    }

    public function getTemplateFile(): string
    {
        // Unified card (view + edit)
        return 'patient/card/preference_card_inline.html.twig';
    }

    public function getTemplateVariables(): array
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $templateVars = parent::getTemplateVariables();
        $dispatchResult = $this->getEventDispatcher()->dispatch(new RenderEvent(self::CARD_ID), RenderEvent::EVENT_HANDLE);
        $this->handlePost();

         $loincCodes  = $this->service->getAvailableLoincCodes();
        $result = $this->service->getPreferencesByPatient($this->pid) ?? [];

        $preferences = [];
        if (!empty($result)) {
            foreach ($result as $row) {
                $preferences[] = [
                    // IDs
                    'id' => $row['id'],
                    'patient_id' => $row['patient_id'],

                    'effective_datetime' => $row['effective_datetime'] ?? $row['created_at'],
                    'recorded_date' => $row['effective_datetime'] ?? $row['created_at'],
                    'updated_at' => $row['updated_at'],

                    'observation_code' => $row['observation_code'],
                    'observation_code_text' => $row['observation_code_text'],
                    'observation_code_system' => $row['observation_code_system'] ?? 'http://loinc.org',

                    'code_display' => $row['observation_code_text'],

                    'value_type' => $row['value_type'] ?? 'coded',
                    'value_code' => $row['value_code'] ?? null,
                    'value_display' => $row['value_display'] ?? null,
                    'value_code_system' => $row['value_code_system'] ?? null,
                    'value_boolean' => $row['value_boolean'] ?? null,
                    'value_text' => $row['value_text'] ?? null,

                    // Metadata
                    'status' => $row['status'] ?? 'final',
                    'note' => $row['note'] ?? '',

                    // User info
                    'user_id' => $row['created_by'] ?? $row['user_id'] ?? null,
                    'user_display' => $this->getUserDisplay($row['created_by'] ?? $row['user_id'] ?? null),
                ];
            }
        }
        $canWrite = AclMain::aclCheckCore('patients', 'demo', '', 'write');
        $pref = [
            'title'            => xl('Treatment Intervention Preferences'),
            'type'             => 'treatment_intervention',
            'pid'              => $this->pid,
            'auth'             => $canWrite,
            'can_write'        => $canWrite,
            'webroot'          => OEGlobalsBag::getInstance()->getKernel()->getWebRoot(),
            'csrf_token'       => CsrfUtils::collectCsrfToken(session: $session),
            'preferences'      => $preferences,
            'loinc_codes'      => $loincCodes,
            'current_datetime' => date('Y-m-d\TH:i'),
            'message'          => $this->flashMessage,
            'message_is_error' => $this->flashIsError,
        ];

        return array_merge($templateVars, $pref);
    }


    /**
     * Get display name for user
     *
     * @param int|null $userId
     * @return string
     */
    private function getUserDisplay($userId)
    {
        if (empty($userId)) {
            return '';
        }

        $sql = "SELECT CONCAT(fname, ' ', lname) as name FROM users WHERE id = ?";
        $result = QueryUtils::querySingleRow($sql, [(int)$userId]);
        return $result['name'] ?? '';
    }

    public function canAdd(): bool
    {
        return true;
    }
    public function canEdit(): bool
    {
        return true;
    }
    public function getTitle(): string
    {
        return xl('Treatment Intervention Preferences');
    }
    public function getIdentifier(): string
    {
        return 'card_treatment_preferences';
    }
    public function isInitiallyCollapsed(): bool
    {
        return (UserSettingsService::getUserSetting('card_treatment_preferences') == 0);
    }
    public function getBackgroundColorClass(): string
    {
        return '';
    }
    public function getTextColorClass(): string
    {
        return '';
    }

    private function handlePost(): void
    {
        $request = $this->request;

        if ($request->getMethod() !== 'POST') {
            return;
        }
        if ($request->request->getString('pref_type') !== 'treatment_intervention') {
            return;
        }
        CsrfUtils::checkCsrfInput(INPUT_POST, key: 'csrf_token', dieOnFail: true);
        if (!AclMain::aclCheckCore('patients', 'demo', '', 'write')) {
            return;
        }

        switch ($request->request->getString('action')) {
            case 'save':
                $idInput = $request->request->getString('id');
                $id = $idInput !== ''
                    ? filter_var($idInput, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
                    : null;
                $data = $this->collectPost($request->request->all());
                if ($id) {
                    if ($this->service->update($id, $data, $this->pid)) {
                        $this->flashMessage = xl('Preference updated');
                    } else {
                        $this->flashMessage = xl('Preference not updated');
                        $this->flashIsError = true;
                    }
                } else {
                    $this->service->insert($data);
                    $this->flashMessage = xl('Preference saved');
                }
                break;
            case 'delete':
                $id = $request->request->getInt('id');
                if ($id && $this->service->delete($id, $this->pid)) {
                    $this->flashMessage = xl('Preference deleted');
                } else {
                    $this->flashMessage = xl('Preference not deleted');
                    $this->flashIsError = true;
                }
                break;
        }
    }

    private function collectPost(array $post): array
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $uid = $session->get('authUserID');

        return [
            'patient_id'            => $this->pid,  // ← was 'pid'
            'observation_code'      => trim($post['observation_code'] ?? ''),
            'observation_code_text' => trim($post['observation_code_text'] ?? ''),
            'value_type'            => trim($post['value_type'] ?? 'coded'),
            'value_code'            => trim($post['value_code'] ?? ''),
            'value_code_system'     => trim($post['value_code_system'] ?? ''),
            'value_display'         => trim($post['value_display'] ?? ''),
            'value_text'            => trim($post['value_text'] ?? ''),
            'value_boolean'         => $post['value_boolean'] ?? null,
            'status'                => trim($post['status'] ?? 'final'),
            'effective_datetime'    => trim($post['effective_datetime'] ?? date('Y-m-d H:i:s')),
            'note'                  => trim($post['note'] ?? ''),
            'created_by'            => $uid,
            'updated_by'            => $uid,
        ];
    }
}
