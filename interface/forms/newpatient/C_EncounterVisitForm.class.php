<?php

/**
 * Controller class for the encounter form (new and view) scripts.  It is responsible for rendering the encounter form.
 * I keep similar class names as to other forms.  This is to keep consistency in the codebase.  At some point
 * we may want to move all of these into the src folders but as these form folders can be moved around and are
 * supposed to be self-contained, I'm leaving this here.
 * TODO: investigate moving this into the src/ folder.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Ranganath Pathak <pathak@scrs1.org>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019 Ranganath Pathak <pathak@scrs1.org>
 * @copyright Copyright (c) 2025 Mountain Valley Health <mvhinspire@mountainvalleyhealthinc.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 * @license   There are segments of code in this file that have been generated via Claude.ai and are licensed as Public Domain.  They have been marked with a header and footer.
 */

namespace OpenEMR\Forms\NewPatient;

use OpenEMR\BC\Utilities;
use OpenEMR\Billing\MiscBillingOptions;
use OpenEMR\Billing\POSRef;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Twig\TwigContainer;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\Kernel;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Core\TemplatePageEvent;
use OpenEMR\OeUI\RenderFormFieldHelper;
use OpenEMR\Services\FacilityService;
use OpenEMR\Services\ListService;
use OpenEMR\Services\UserService;
use OpenEMR\Services\UserTaxonomyService;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Twig\Environment;
use Twig\TwigFunction;

use function sqlFetchArray;
use function sqlStatement;

/**
 * @phpstan-import-type UsersRow from \OpenEMR\Common\Database\TableTypes
 */
class EncounterVisitFormController
{
    private readonly Environment $twig;

    private readonly EventDispatcherInterface $eventDispatcher;

    private string $mode;
    private bool $viewmode;

    /**
     * @throws \Exception
     */
    public function __construct(
        $templatePath,
        Kernel $kernel,
        private readonly array $issueTypes,
    ) {
        // Initialize Twig
        $twig = new TwigContainer($templatePath . '/templates/', OEGlobalsBag::getInstance()->getKernel());
        $this->twig = $twig->getTwig();
        // add a local twig function so we can make this work properly w/o too many modifications in the twig file
        $this->twig->addFunction(new TwigFunction('displayOptionClass', $this->displayOption(...)));
        $this->eventDispatcher = $kernel->getEventDispatcher();
        $this->viewmode = false;
        $this->mode = 'edit';
    }

    private function setMode(?string $mode): void
    {
        if (in_array($mode, ['new', 'edit', 'followup'], true)) {
            $this->mode = $mode;
        } else {
            throw new \InvalidArgumentException('Invalid mode provided');
        }
    }


    public function displayOption($field)
    {
        $displayMode = $this->viewmode && $this->mode !== "followup" ? "edit" : "new";
        echo RenderFormFieldHelper::shouldDisplayFormField(OEGlobalsBag::getInstance()->get($field), $displayMode) ? '' : 'd-none';
    }

    public function getCareTeamFacilityForPatient($pid): ?string
    {
        // TODO: We should put helper methods into CareTeamService for this.
        $care_team_facility = sqlQuery("SELECT `care_team_facility` FROM `patient_data` WHERE `pid` = ?", [$pid]);
        // TODO: @adunsulag right now care facility is an array... the original code in common.php treats this as a single value
        // we need to look at fixing this if there is multiple facilities
        if (!empty($care_team_facility['care_team_facility'])) {
            $facilities = explode("|", (string) $care_team_facility['care_team_facility']);
            return $facilities[0] ?? null;
        }
        return null;
    }


    /**
     * Providers with more than one taxonomy code: provider id => [code, name] pairs, primary first.
     *
     * @return array<int, list<array{code: string, name: string}>>
     */
    public function getProviderTaxonomiesForTemplate(): array
    {
        $service = new UserTaxonomyService();
        $names = $service->getNames();
        $choices = [];
        foreach ($service->getChoicesByUser() as $userId => $codes) {
            $choices[$userId] = array_map(
                static fn(string $code): array => ['code' => $code, 'name' => $names[$code] ?? ''],
                $codes
            );
        }
        return $choices;
    }

// Get providers list
    /**
     * @param bool $isUpdate the form edits a saved encounter (not a new one or a followup)
     */
    public function getProvidersForTemplate(UserService $userService, $encounter, bool $isUpdate = false): array
    {
        $users = $userService->getActiveUsers();
        $provider_id = (int)$encounter['provider_id'];
        $providers = [];
        if ($provider_id === 0) {
            // No provider yet: default to the logged-in user only if they are a provider.
            // Otherwise nothing is selected and the user has to pick one.
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            $authUserID = $session->get('authUserID');
            $authUserID = is_numeric($authUserID) ? (int)$authUserID : 0;
            foreach ($users as $user) {
                if ((int)$user['id'] === $authUserID && $user['authorized'] == 1) {
                    $provider_id = $authUserID;
                    break;
                }
            }
        }
        foreach ($users as $user) {
            $p_id = (int)$user['id'];
            $flag_it = "";
            if ($user['authorized'] != 1) {
                if ($p_id === $provider_id) {
                    $flag_it = " (" . xl("Non-Provider") . ")";
                } else {
                    continue;
                }
            }

            $providers[] = [
                'id' => $user['id'],
                'name' => $this->providerName($user) . $flag_it,
                'selected' => ($provider_id == $p_id)
            ];
        }
        // A saved encounter keeps its provider even if that user is no longer
        // active, so it can be saved without picking someone else. A new encounter
        // or a followup never starts with an inactive provider.
        if ($isUpdate && $provider_id !== 0 && array_filter($providers, static fn(array $p): bool => $p['selected']) === []) {
            $saved = $userService->getUser($provider_id);
            if (is_array($saved)) {
                $providers[] = [
                    'id' => $saved['id'],
                    'name' => $this->providerName($saved) . " (" . xl("Inactive") . ")",
                    'selected' => true,
                ];
            }
        }
        return $providers;
    }

    /**
     * @param UsersRow $user
     */
    private function providerName(array $user): string
    {
        return $user['fname'] . ' ' . ($user['mname'] ? $user['mname'] . ' ' : '') .
            $user['lname'] . ($user['suffix'] ? ', ' . $user['suffix'] : '') .
            ($user['valedictory'] ? ', ' . $user['valedictory'] : '');
    }
// GENERATED BY claude.ai January 30th 2025 -- HEADER
// Get facilities list
    /**
     * @param mixed $default_fac_override the facility to select
     * @param ?int  $visitFacilityId      an existing visit's facility, listed and selected even when it is no
     *                                    longer a service location; null for a new visit
     * @return array<array{id: mixed, name: mixed, pos_code: mixed, selected: bool}>
     */
    public function getFacilitiesForTemplate(FacilityService $facilityService, mixed $default_fac_override, ?int $visitFacilityId = null): array
    {
        $facilities = $facilityService->getAllServiceLocations();

        $facilities = array_map(function (array $facility) use ($default_fac_override): array {
            return [
                'id' => $facility['id'],
                'name' => $facility['name'],
                'pos_code' => $facility['pos_code'],
                'selected' => $default_fac_override == $facility['id']
            ];
        }, $facilities);
        // Without it the form shows no facility for the visit, and changing the field
        // could not put the visit's own facility back.
        $visitFacility = $this->facilityMissingFrom($facilities, $facilityService, $visitFacilityId);
        if ($visitFacility !== null) {
            $facilities[] = [
                'id' => $visitFacility['id'],
                'name' => $visitFacility['name'] . ' (' . xl('Not a Service Location') . ')',
                'pos_code' => $visitFacility['pos_code'],
                'selected' => true,
            ];
        }
        // if there is only one facility that is the one we select by default.
        if (count($facilities) === 1) {
            foreach (array_keys($facilities) as $only) {
                $facilities[$only]['selected'] = true;
            }
        }
        return $facilities;
    }

// START AI GENERATED CODE
    /**
     * @return list<array{id: mixed, name: mixed, selected: bool}>
     */
    public function getBillingFacilityForTemplate(FacilityService $facilityService, $default_bill_fac = null, ?int $visitBillingFacilityId = null): array
    {
        // Determine default billing facility
        if (empty($default_bill_fac)) {
            // Use the currently logged in user's billing facility if set
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            $user_facility = $facilityService->getFacilityForUser($session->get('authUserID'));
            if (!empty($user_facility) && $user_facility['billing_location'] == '1') {
                $default_bill_fac = $user_facility['id'];
            } else {
                // Otherwise try to find a primary business entity or billing location
                $tmp_be = $facilityService->getPrimaryBusinessEntity();
                $tmp_bl = $facilityService->getPrimaryBillingLocation();
                $default_bill_fac = !empty($tmp_be['id']) ? $tmp_be['id'] :
                    (!empty($tmp_bl['id']) ? $tmp_bl['id'] : null);
            }
        }

        // Get list of facilities for dropdown
        $fres = $facilityService->getAllBillingLocations();
        $billingFacilities = [];
        foreach ($fres as $frow) {
            $billingFacilities[] = [
                'id' => $frow['id'],
                'name' => $frow['name'],
                'selected' => ($frow['id'] == $default_bill_fac)
            ];
        }
        // Without it the field would be blank, and saving the visit would clear its billing facility.
        $visitBillingFacility = $this->facilityMissingFrom($billingFacilities, $facilityService, $visitBillingFacilityId);
        if ($visitBillingFacility !== null) {
            $billingFacilities[] = [
                'id' => $visitBillingFacility['id'],
                'name' => $visitBillingFacility['name'] . ' (' . xl('Not a Billing Location') . ')',
                'selected' => true,
            ];
        }

        return $billingFacilities;
    }

    /**
     * The facility when $list lacks it, as after it stopped being a service or billing location;
     * null when it is listed, not given, or not found.
     *
     * @param array<array{id: mixed}> $list
     * @return ?array{id: int, name: string, pos_code: string}
     */
    private function facilityMissingFrom(array $list, FacilityService $facilityService, ?int $facilityId): ?array
    {
        if ($facilityId === null || $facilityId <= 0) {
            return null;
        }
        foreach ($list as $item) {
            if (is_numeric($item['id']) && (int) $item['id'] === $facilityId) {
                return null;
            }
        }
        $facility = $facilityService->getById($facilityId);
        if (!is_array($facility)) {
            return null;
        }
        $name = $facility['name'] ?? '';
        $posCode = $facility['pos_code'] ?? '';
        return [
            'id' => $facilityId,
            'name' => is_string($name) ? $name : '',
            'pos_code' => is_scalar($posCode) ? (string) $posCode : '',
        ];
    }
// END AI GENERATED CODE


// Get visit categories
    public function getVisitCategoriesForTemplate($viewmode, $encounter, $default_visit_category): array
    {
        $visitSQL = "SELECT pc_catid, pc_catname, pc_cattype
                 FROM openemr_postcalendar_categories
                 WHERE pc_active = 1 AND pc_cattype IN (0,3)
                 AND pc_constant_id != 'no_show'
                 ORDER BY pc_seq";

        $categories = [];
        $result = sqlStatement($visitSQL);
        while ($row = sqlFetchArray($result)) {
            // Skip therapy group categories if not enabled
            // TODO: @adunsulag magic number 3 needs to be replaced as to wha        // TODO: t this value is...
            if ($row['pc_cattype'] == 3 && !OEGlobalsBag::getInstance()->getBoolean('enable_group_therapy')) {
                continue;
            }

            // Check ACL
            $postCalendarCategoryACO = AclMain::fetchPostCalendarCategoryACO($row['pc_catid']);
            if ($postCalendarCategoryACO) {
                $postCalendarCategoryACO = explode('|', (string) $postCalendarCategoryACO);
                if (!AclMain::aclCheckCore($postCalendarCategoryACO[0], $postCalendarCategoryACO[1], '', 'write')) {
                    continue;
                }
            }

            $item = [
                'id' => $row['pc_catid'],
                'name' => xl_appt_category($row['pc_catname']),
                'selected' => ($viewmode && $encounter['pc_catid'] == $row['pc_catid'])
            ];
            if (!$viewmode && $default_visit_category == $row['pc_catid']) {
                $item['selected'] = true;
            }
            $categories[] = $item;
        }

        return $categories;
    }
    public function sensitivity_compare($a, $b): int
    {
        return ($a[2] < $b[2]) ? -1 : 1;
    }

// Get sensitivity options
    public function getSensitivitiesForTemplate($encounter): array
    {
        $viewmode = $this->viewmode;

        $sensitivities = AclExtended::aclGetSensitivities();
        if (!$sensitivities || !count($sensitivities)) {
            return [];
        }

        usort($sensitivities, $this->sensitivity_compare(...));

        $options = [];
        foreach ($sensitivities as $value) {
            if (!AclMain::aclCheckCore('sensitivities', $value[1])) {
                continue;
            }

            $options[] = [
                'value' => $value[1],
                'display' => $value[1],
                'selected' => ($viewmode && $encounter['sensitivity'] == $value[1])
            ];
        }

        // Add "None" option
        $options[] = [
            'value' => '',
            'display' => xl('None{{Sensitivity}}'),
            'selected' => ($viewmode && !$encounter['sensitivity'])
        ];

        return $options;
    }

// Get issues for linking
    public function getIssuesForTemplate($pid, $viewmode, $encounter_id, $selectedIssue = null): array
    {

        $issues = [];
        $ires = sqlStatement("SELECT id, type, title, begdate FROM lists WHERE " .
            "pid = ? AND enddate IS NULL " .
            "ORDER BY type, begdate", [$pid]);

        while ($irow = sqlFetchArray($ires)) {
            $tcode = $irow['type'];
            if ($this->issueTypes[$tcode]) {
                $tcode = $this->issueTypes[$tcode][2];
            }

            $selected = false;
            if ($viewmode && $encounter_id) {
                $perow = sqlQuery(
                    "SELECT count(*) AS count FROM issue_encounter WHERE " .
                    "pid = ? AND encounter = ? AND list_id = ?",
                    [$pid, $encounter_id, $irow['id']]
                );
                $selected = ($perow['count'] > 0);
                // NOTE: This issue is not used anywhere in the codebase.  Appears to have been added to support squads but cannot find examples of usage in the codebase
                // TODO: consider whether this should be removed.  Last reviewed January 31st 2025
            } elseif (!empty($selectedIssue) && $selectedIssue == $irow['id']) {
                $selected = true;
            }

            $issues[] = [
                'id' => $irow['id'],
                'type' => $tcode,
                'title' => $irow['title'],
                'date' => $irow['begdate'],
                'selected' => $selected
            ];
        }

        return $issues;
    }

    public function getDefaultEncounterType($viewmode, $encounter)
    {
        $encounter_type_option = $encounter['encounter_type_code'] ?? '';
        if (!empty($encounter_type_option)) {
            $listService = new ListService();
            $codes = $listService->getOptionsByListName('encounter-types', ['codes' => $encounter['encounter_type_code']]);
            if (empty($codes[0])) {
                // we may not have code types installed, in that case we will just use the option-id so we can remember the data
                $option = $listService->getListOption('encounter-types', $encounter_type_option);
                $encounter_type_option = $option['option_id'] ?? '';
            } else {
                $encounter_type_option = $codes[0]['option_id'];
            }
        }
        return $encounter_type_option;
    }

    public function getInCollectionOptionsForTemplate($encounter = null): array
    {
        $options = [
            ['value' => '0', 'title' => xl('No')],
            ['value' => '1', 'title' => xl('Yes')],
        ];
        // For new encounters default to No, for existing use stored value
        $current = ($encounter && isset($encounter['in_collection']))
            ? $encounter['in_collection']
            : '0';
        foreach ($options as &$option) {
            $option['selected'] = ($option['value'] === $current);
        }
        return $options;
    }

    public function getDischargeDispositionsForTemplate($encounter = null): array
    {
        $dispositions = [];

        // Add blank option
        $dispositions[] = [
            'option_id' => '_blank',
            'title' => '-- ' . xl('Select One') . ' --',
            'selected' => false
        ];

        // Get list of discharge dispositions
        $dischargeService = new ListService();
        $dispositionList = $dischargeService->getOptionsByListName('discharge-disposition');

        foreach ($dispositionList as $disposition) {
            $dispositions[] = [
                'option_id' => $disposition['option_id'],
                'title' => $disposition['title'],
                'selected' => ($encounter && isset($encounter['discharge_disposition'])
                    && $encounter['discharge_disposition'] == $disposition['option_id'])
            ];
        }

        return $dispositions;
    }

    public function getTherapyGroupCategoriesForTemplate(): array
    {
        $categories = [];
        $visitSQL = "SELECT pc_catid, pc_catname, pc_cattype
                 FROM openemr_postcalendar_categories
                 WHERE pc_active = 1 AND pc_cattype = 3
                 AND pc_constant_id != 'no_show'
                 ORDER BY pc_seq";

        $result = sqlStatement($visitSQL);
        while ($row = sqlFetchArray($result)) {
            $categories[] = $row['pc_catid'];
        }
        return $categories;
    }

    public function getGroupDataForTemplate($encounter = null): array
    {
        $groupData = [
            'name' => '',
            'group_id' => '',
            'isVisible' => false
        ];

        if (!OEGlobalsBag::getInstance()->getBoolean('enable_group_therapy')) {
            return $groupData;
        }

        $categories = $this->getTherapyGroupCategoriesForTemplate();

        // For existing encounters, get group info if it's a therapy group encounter
        if (
            $encounter && !empty($encounter['external_id'])
            && in_array($encounter['pc_catid'], $categories)
        ) {
            $group = getGroup($encounter['external_id']);
            $groupData['name'] = $group['group_name'];
            $groupData['group_id'] = $encounter['external_id'];
            $groupData['isVisible'] = true;
        } elseif (!empty($categories)) {
            // For new encounters, just set visibility based on whether group categories exist
            $groupData['isVisible'] = true;
        }

        return $groupData;
    }

    public function getPosOptionsForTemplate($facilityPosCode = null): array
    {
        $pc = new POSRef();
        $options = [];
        foreach ($pc->get_pos_ref() as $pos) {
            $options[] = [
                'code' => $pos['code'],
                'title' => $pos['title'],
                // If viewing existing record, use saved pos_code, otherwise use facility default
                'selected' => ($pos['code'] == $facilityPosCode)
            ];
        }
        return $options;
    }

    public function getDuplicateEncounterRecords($viewmode, $pid): array
    {
        $duplicate = ['isDuplicate' => false];
        if (!$viewmode) {
            // Search for an encounter from today
            $erow = sqlQuery("SELECT fe.encounter, fe.date " .
                "FROM form_encounter AS fe, forms AS f WHERE " .
                "fe.pid = ? " .
                " AND fe.date >= ? " .
                " AND fe.date <= ? " .
                " AND " .
                "f.formdir = 'newpatient' AND f.form_id = fe.id AND f.deleted = 0 " .
                "ORDER BY fe.encounter DESC LIMIT 1", [$pid, date('Y-m-d 00:00:00'), date('Y-m-d 23:59:59')]);

            if (!empty($erow['encounter'])) {
                $duplicate = ['isDuplicate' => true, 'encounter' => $erow['encounter'], 'date' => oeFormatShortDate(substr((string) $erow['date'], 0, 10))];
            }
        }
        return $duplicate;
    }

    /**
     * @return void
     * @throws \Twig\Error\LoaderError
     * @throws \Twig\Error\RuntimeError
     * @throws \Twig\Error\SyntaxError
     */
    public function render($pid)
    {

        $session = SessionWrapperFactory::getInstance()->getActiveSession();

// GENERATED BY claude.ai January 30th 2025 -- FOOTER

        $mode = (!empty($_GET['mode'])) ? $_GET['mode'] : 'new';

        $viewmode = false;
        if (!empty($_GET['id'])) {
            $viewmode = true;
        }

// "followup" mode is relevant when enable follow up encounters global is enabled
// it allows the user to duplicate past encounter and connect between the two
// under this mode the facility and the visit category will be same as the origin and in readonly
        if ($mode === "followup") {
            $encounter = (!empty($_GET['enc'])) ? (int)$_GET['enc'] : null;
            if (!is_null($encounter)) {
                $viewmode = true;
                $_REQUEST['id'] = $encounter;
            }
        }
        $this->setMode($mode);
        $this->viewmode = $viewmode;


        $encounter = null;
        $encounter_followup = null;
        $encounter_followup_id = null;
        $followup_date = null;
        if ($viewmode) {
            $id = $_REQUEST['id'] ?? '';
            $result = sqlQuery("SELECT * FROM form_encounter WHERE id = ?", [$id]);
            if (!is_array($result)) {
                throw new \RuntimeException('Encounter not found for id ' . var_export($id, true));
            }
            $encounter = $result;
            // it won't encode in the JSON if we don't convert this.
            $encounter['uuid'] = $result['uuid'] !== null
                ? UuidRegistry::uuidToString($result['uuid'])
                : '';
            $encounter_followup_id = $encounter['parent_encounter_id'] ?? null;
            if ($encounter_followup_id) {
                $q = "SELECT fe.date as date, fe.encounter as encounter FROM form_encounter AS fe " .
                    "JOIN forms AS f ON f.form_id = fe.id AND f.encounter = fe.encounter " .
                    "WHERE fe.id = ? AND f.deleted = 0 ";
                $followup_enc = sqlQuery($q, [$encounter_followup_id]);
                $followup_date = date("m/d/Y", strtotime((string) $followup_enc['date']));
                $encounter_followup = $followup_enc['encounter'];
            }
            // @todo why is this here?
            if ($mode === "followup") {
                $followup_date = date("m/d/Y", strtotime((string) $encounter['date']));
                $encounter_followup = $encounter['encounter'];
                $encounter['reason'] = '';
                $encounter['date'] = date('Y-m-d H:i:s');
                $parentEncounterId = $encounter['id'];
            }

            $sensitivity = $encounter['sensitivity'];
            if (is_string($sensitivity) && $sensitivity !== '' && !AclMain::aclCheckCore('sensitivities', $sensitivity)) {
                AccessDeniedHelper::denyWithTemplate(
                    "ACL check failed for sensitivities/$sensitivity: Patient Encounter",
                    xl("Patient Encounter")
                );
            }
        }

        $isUpdate = $viewmode && $mode !== "followup";
        $displayMode = $isUpdate ? "edit" : "new";
        $posCode = '';

// Prepare data for template
        $issuesEnabled = OEGlobalsBag::getInstance()->get('enc_enable_issues') !== RenderFormFieldHelper::HIDE_ALL;
        $issuesAuth = true;
        foreach ($this->issueTypes as $type => $dummy) {
            if (!AclMain::aclCheckIssue($type, '', 'write')) {
                $issuesAuth = false;
                break;
            }
        }

// Set up page display variables
        $headingTitle = $viewmode ? xl('Patient Encounter Form') : xl('New Encounter Form');

// UI settings
        $arrOeUiSettings = [
            'heading_title' => $headingTitle,
            'include_patient_name' => true,
            'expandable' => false,
            'expandable_files' => [],
            'action' => "",
            'action_title' => "",
            'action_href' => "",
            'show_help_icon' => true,
            'help_file_name' => "common_help.php"
        ];


// Gets validation rules from Page Validation list.
// Note that for technical reasons, we are bypassing the standard validateUsingPageRules() call.
        $validationConstraints = collectValidationPageRules("/interface/forms/newpatient/common.php");
        if (empty($validationConstraints)) {
            $validationConstraints = [];
        } else {
            // grab our validation constraints
            $validationConstraints = json_decode((string) $validationConstraints["new_encounter"]["rules"], true);
            if ($validationConstraints === false) {
                $validationConstraints = [];
                (new \OpenEMR\Common\Logging\SystemLogger())->error("EncounterVisitFormController: Error decoding validation constraints for encounter form");
            }
        }

        // A new encounter takes today's appointment provider; without one,
        // getProvidersForTemplate() picks the default.
        $provider_id = null;
        $facilityService = new FacilityService();
        $default_fac_override = $encounter['facility_id'] ?? $this->getDefaultFacilityForNewEncounters($pid, $facilityService);
        if (!$viewmode) {
            //
            $now = date('Y-m-d');
            $encnow = date('Y-m-d 00:00:00');
            $time = date("H:i:00");
            $q = "SELECT pc_aid, pc_facility, pc_billing_location, pc_catid, pc_startTime" .
                " FROM openemr_postcalendar_events WHERE pc_pid=? AND pc_eventDate=?" .
                " ORDER BY pc_startTime ASC";
            $q_events = sqlStatement($q, [\OpenEMR\Services\AppointmentService::calendarPidOrNull($pid), $now]);
            while ($override = sqlFetchArray($q_events)) {
                $q = "SELECT fe.encounter as encounter FROM form_encounter AS fe " .
                    "JOIN forms AS f ON f.form_id = fe.id AND f.encounter = fe.encounter " .
                    "WHERE fe.pid=? AND fe.date=? AND fe.provider_id=? AND f.deleted=0";
                $q_enc = sqlQuery($q, [$pid, $encnow, $override['pc_aid']]);
                if (!empty($override) && is_array($override) && empty($q_enc['encounter'])) {
                    $provider_id = $override['pc_aid'];
                    $default_bill_fac_override = $override['pc_billing_location'];
                    $default_fac_override = $override['pc_facility'];
                    $default_catid_override = $override['pc_catid'];
                }
            }
            // set some defaults
            $encounter = [
                'provider_id' => $provider_id
                // no encounter or anything
                ,'facility_id' => $default_fac_override
                ,'billing_facility' => $default_bill_fac_override ?? ''
                ,'pc_catid' => $default_catid_override ?? ''
                ,'date' => date('Y-m-d H:i:00')
                ,'in_collection' => 0

            ];
            // note we don't set provider id here as an else as we want what is saved in the record.
        } else {
            $default_fac_override = $encounter['facility_id'] ?? $default_fac_override;
        }


        $MBO = new MiscBillingOptions();
        // Preselect the encounter's saved referring provider, else the
        // patient's referring provider from Demographics > Choices.
        $referringProviderId = MiscBillingOptions::providerId($encounter['referring_provider_id'] ?? null)
            ?? MiscBillingOptions::providerId(QueryUtils::fetchSingleValue(
                'SELECT ref_providerID FROM patient_data WHERE pid = ?',
                'ref_providerID',
                [$pid]
            ));
        $referringProviders = array_map(function (array $provider) use ($referringProviderId): array {
            $provider['selected'] = $referringProviderId !== null
                && MiscBillingOptions::providerId($provider['id'] ?? null) === $referringProviderId;
            return $provider;
        }, $MBO->getReferringProviders());

        $orderingProviders = array_map(function (array $provider) use ($encounter): array {
            $provider['selected'] = $provider['id'] == ($encounter['ordering_provider_id'] ?? 0);
            return $provider;
        }, $MBO->getOrderingProviders());


        $facilities = $this->getFacilitiesForTemplate(
            $facilityService,
            $default_fac_override,
            $viewmode && is_numeric($encounter['facility_id'] ?? null) ? (int) $encounter['facility_id'] : null
        );
        $posCode = '';
        foreach ($facilities as $facility) {
            if ($facility['selected']) {
                // if the $default_fac_override is not set, we want to use the default determined by the
                // getFacilitiesForTemplate function so it gets saved in the DOM.
                $default_fac_override = $facility['id'];
                $posCode = $facility['pos_code'];
                break;
            }
        }
// START AI GENERATED CODE
// If viewing an existing encounter, use its POS code instead of facility default
        $facilityPosCode = EncounterPosCode::toSelect($viewmode, $encounter['pos_code'] ?? null, $posCode);
        $billingFacilities = $this->getBillingFacilityForTemplate(
            $facilityService,
            $encounter['billing_facility'] ?? null,
            $viewmode && $mode !== "followup" && is_numeric($encounter['billing_facility'] ?? null) ? (int) $encounter['billing_facility'] : null
        );
        $inCollectionOptions = $this->getInCollectionOptionsForTemplate($encounter);
        $dischargeDispositions = $this->getDischargeDispositionsForTemplate($viewmode ? $encounter : null);
        $groupData = $this->getGroupDataForTemplate($viewmode ? $encounter : null);
// Add therapy group categories to template data
        $therapyGroupCategories = $this->getTherapyGroupCategoriesForTemplate();
        $posOptions = $this->getPosOptionsForTemplate($facilityPosCode);
// END AI GENERATED CODE

        if (Utilities::isDateEmpty($encounter['onset_date'] ?? null)) {
            $encounter['onset_date'] = null;
        }

        $viewArgs = [
            'globals' => $GLOBALS,
            'viewmode' => $viewmode,
            'mode' => $mode,
            'saveMode' => $isUpdate ? "update" : "new",
            'encounter' => $encounter,
            'encounter_followup' => $encounter_followup,
            'followup_date' => $followup_date,
            'pageTitle' => xl('Patient Encounter'),
            'facilities' => $facilities,
            'providers' => $this->getProvidersForTemplate(new UserService(), $encounter, $isUpdate),
            'providerTaxonomies' => $this->getProviderTaxonomiesForTemplate(),
            'encounterTaxonomy' => $encounter['provider_taxonomy'] ?? '',
            'visitCategories' => $this->getVisitCategoriesForTemplate($viewmode, $encounter, OEGlobalsBag::getInstance()->getString('default_visit_category')),
            'sensitivities' => $this->getSensitivitiesForTemplate($encounter),
            'issuesEnabled' => $issuesEnabled,
            'issuesAuth' => $issuesAuth,
            // TODO: it doesn't seem like canAddIssues is ever going to be different than issuesAuth value... so not sure why they are separate.
            'canAddIssues' => AclMain::aclCheckCore('patients', 'med', '', 'write'),
            'issues' => $issuesEnabled && $issuesAuth ? $this->getIssuesForTemplate($pid, $viewmode, $encounter['encounter'] ?? null, $_REQUEST['issue'] ?? null) : [],
            // END AI GENERATED CODE
            'CSRF_TOKEN_FORM' => CsrfUtils::collectCsrfToken(session: $session),
            'bodyClass' => $body_javascript ?? '',
            'oemrUiSettings' => $arrOeUiSettings,
            'formAction' => '/interface/forms/newpatient/save.php',
            'language_direction' => $session->get('language_direction') ?? 'ltr',
            'validationConstraints' => $validationConstraints ?? [],
            'selectedFacilityId' => $default_fac_override,
            'defaultClassCodeValue' => $viewmode ? $encounter['class_code'] : null, // null selects the list's default option
            'defaultEncounterTypeValue' => $viewmode ? $this->getDefaultEncounterType($viewmode, $encounter) : '',
            'pid' => $pid,
            'referringProviders' => $referringProviders,
            'orderingProviders' => $orderingProviders,
            'billingFacilities' => $billingFacilities,
            'defaultReferralSource' => $viewmode ? $encounter['referral_source'] : '',
            'parentEncounterId' => $parentEncounterId ?? '',
            // START AI GENERATED CODE
            'showInCollection' => (!OEGlobalsBag::getInstance()->getBoolean('hide_billing_widget')),
            'inCollectionOptions' => $inCollectionOptions,
            'dischargeDispositions' => $dischargeDispositions,
            'groupData' => $groupData,
            'therapyGroupCategories' => $therapyGroupCategories,
            'enableGroupTherapy' => OEGlobalsBag::getInstance()->getBoolean('enable_group_therapy'),
            'isPosEnabled' => OEGlobalsBag::getInstance()->getBoolean('set_pos_code_encounter'),
            'posOptions' => $posOptions,
            'textTemplatesEnabled' => OEGlobalsBag::getInstance()->getBoolean('text_templates_enabled'),
            'duplicate' => $this->getDuplicateEncounterRecords($viewmode, $pid),
        ];
        // END AI GENERATED CODE

        $layout = "newpatient/common.html.twig";
        $templatePageEvent = new TemplatePageEvent('newpatient/common.php', [], $layout, $viewArgs);
        $event = $this->eventDispatcher->dispatch($templatePageEvent, TemplatePageEvent::RENDER_EVENT);
        if (!$event instanceof TemplatePageEvent) {
            throw new \RuntimeException('Invalid event returned from template page event');
        }
// Render template
        echo $this->twig->render($event->getTwigTemplate(), $event->getTwigVariables());
    }


    public function getDefaultFacilityForNewEncounters($pid, FacilityService $facilityService)
    {
        $default_fac_override = null;
        if (OEGlobalsBag::getInstance()->getBoolean('set_service_facility_encounter')) {
            $default_fac_override = $this->getCareTeamFacilityForPatient($pid);
        }
        if (empty($default_fac_override)) {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            $user_facility = $facilityService->getFacilityForUser($session->get('authUserID'));
            $default_fac_override = $user_facility['id'] ?? null;
        }
        return $default_fac_override;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(EncounterVisitFormController::class, 'OpenEMR\\Forms\\NewPatient\\C_EncounterVisitForm');
