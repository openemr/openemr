<?php

/**
 * Recall Board data preparation/presentation logic.
 *
 * Separates request parsing and data gathering from template rendering.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2024-2026 OpenEMR <dev@open-emr.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Views\RecallBoard;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Recall\RecallBoardToolbarEvent;
use OpenEMR\Services\RecallService;

class RecallBoardPresenter
{
    public function __construct(private readonly RecallService $recallService = new RecallService())
    {
    }

    private function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Build the view model for the recall board.
     *
     * @param array<string,mixed> $request
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function buildBoardViewModel(array $request = [], array $options = []): array
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $globals = OEGlobalsBag::getInstance();

        $rcb_selectors = $this->str($options['rcb_selectors'] ?? 'block');
        $rcb_facility = $this->str($options['rcb_facility'] ?? '');
        $rcb_provider = $this->str($options['rcb_provider'] ?? '');

        $form_patient_id = $this->str($request['form_patient_id'] ?? '');
        $form_patient_name = $this->str($request['form_patient_name'] ?? '');
        $setting_selectors = $this->str($session->get('setting_selectors') ?? 'block');

        $from_date = $this->parseDate($request['form_from_date'] ?? null, date('Y-m-d', strtotime('-6 months')));
        $to_date = $this->parseDate($request['form_to_date'] ?? null, $this->defaultToDate($globals));

        $facilityId = $this->int($request['form_facility'] ?? $rcb_facility);
        $providerId = $this->int($request['form_provider'] ?? $rcb_provider);
        $patientId = (int) $form_patient_id;
        $patientName = $form_patient_name;

        $recalls = $this->recallService->getRecalls(
            $from_date,
            $to_date,
            $facilityId ?: null,
            $providerId ?: null,
            $patientId ?: null,
            $patientName !== '' ? $patientName : null
        );

        $facilities = QueryUtils::fetchRecords("SELECT id, name FROM facility ORDER BY id");
        $providers = QueryUtils::fetchRecords(
            "SELECT id, lname, fname, suffix FROM users WHERE authorized = 1 AND active = 1 ORDER BY lname, fname"
        );

        $facilityNames = $this->facilityNamesForRows();
        $providerNames = $this->providerNamesForRows();

        $rows = [];
        foreach ($recalls as $recall) {
            $row = $this->buildRecallRow($recall, $facilityNames, $providerNames, $rcb_facility, count($facilities), count($providers), $globals);
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        $dispatcher = $globals->getKernel()->getEventDispatcher();
        $event = new RecallBoardToolbarEvent();
        $dispatcher->dispatch($event, RecallBoardToolbarEvent::EVENT_NAME);

        return [
            'rcb_selectors' => $rcb_selectors,
            'setting_selectors' => $setting_selectors,
            'rcb_facility' => $rcb_facility,
            'rcb_provider' => $rcb_provider,
            'form_provider_posted' => array_key_exists('form_provider', $request),
            'form_patient_id' => $form_patient_id,
            'form_patient_name' => $form_patient_name,
            'from_date' => $from_date,
            'to_date' => $to_date,
            'facilities' => $facilities,
            'providers' => $providers,
            'facility_count' => count($facilities),
            'provider_count' => count($providers),
            'selected_facility' => $request['form_facility'] ?? $rcb_facility,
            'selected_provider' => $request['form_provider'] ?? $rcb_provider,
            'rows' => $rows,
            'show_postcards' => (bool) ($globals->get('recall_board_enable_postcards') ?? true),
            'show_labels' => (bool) ($globals->get('recall_board_enable_labels') ?? true),
            'postcard_template' => $this->str($globals->get('recall_board_postcard_top') ?? ''),
            'practice_name' => $this->str(QueryUtils::fetchSingleValue("SELECT name FROM facility WHERE primary_business_entity='1' LIMIT 1", 'name', []) ?? ''),
            'practice_phone' => $this->str(QueryUtils::fetchSingleValue("SELECT phone FROM facility WHERE primary_business_entity='1' LIMIT 1", 'phone', []) ?? ''),
            'practice_address' => $this->str(QueryUtils::fetchSingleValue("SELECT CONCAT(street, '\n', city, ', ', state, ' ', postal_code) AS addr FROM facility WHERE primary_business_entity='1' LIMIT 1", 'addr', []) ?? ''),
            'postcard_back_url' => $globals->getString('webroot') . '/public/images/postcard_back.svg',
            'toolbar_html' => $event->getHtml(),
            'webroot' => $globals->getString('webroot'),
            'srcdir' => $globals->getString('srcdir'),
            'ptkr_show_pid' => $globals->getBoolean('ptkr_show_pid'),
            'csrf_token_form' => \OpenEMR\Common\Csrf\CsrfUtils::collectCsrfToken(session: $session),
            'auth_user_id' => $session->get('authUserID'),
            'user_authorized' => (bool) $session->get('userauthorized'),
        ];
    }

    /**
     * Build the view model for the add/edit recall form.
     *
     * @param array<string,mixed> $request
     * @param array<string,mixed> $patient
     * @return array<string,mixed>
     */
    public function buildAddRecallViewModel(array $request = [], array $patient = [], ?int $userid = null): array
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $globals = OEGlobalsBag::getInstance();

        $pid = $request['recall_pid'] ?? ($patient['pid'] ?? 'new');
        $providers = QueryUtils::fetchRecords("SELECT id, username, fname, lname FROM users WHERE authorized != 0 AND active = 1 ORDER BY lname, fname");
        $facilities = QueryUtils::fetchRecords("SELECT id, name, primary_business_entity FROM facility WHERE service_location != 0");

        $defaultProvider = $session->get('authUserID');
        $pcUsernames = $session->get('pc_username');
        $pcUsernameList = is_array($pcUsernames) ? array_values($pcUsernames) : [];
        if ($pcUsernameList !== []) {
            $firstUsername = $pcUsernameList[0] ?? null;
            if (is_scalar($firstUsername)) {
                $results = QueryUtils::fetchRecords("SELECT id FROM users WHERE username=?", [(string) $firstUsername]);
                $firstId = $results[0]['id'] ?? null;
                if (is_numeric($firstId)) {
                    $defaultProvider = (int) $firstId;
                }
            }
        }
        if ($userid) {
            $defaultProvider = $userid;
        }

        return [
            'pid' => $pid,
            'patient' => $patient,
            'providers' => $providers,
            'facilities' => $facilities,
            'default_provider' => $defaultProvider,
            'csrf_token_form' => \OpenEMR\Common\Csrf\CsrfUtils::collectCsrfToken(session: $session),
            'webroot' => $globals->getString('webroot'),
            'srcdir' => $globals->getString('srcdir'),
        ];
    }

    private function parseDate(mixed $value, string $default): string
    {
        if (!is_string($value) || $value === '') {
            return $default;
        }
        // The datepicker submits in the user's configured short-date format
        // (0 = MM/DD/YYYY, 1 = DD/MM/YYYY, 2 = YYYY-MM-DD); parse it as such
        // first so DD/MM sites are not silently swapped by date_create().
        $formatBySetting = [0 => 'm/d/Y', 1 => 'd/m/Y', 2 => 'Y-m-d'];
        $format = $formatBySetting[OEGlobalsBag::getInstance()->getInt('date_display_format', 0)] ?? 'm/d/Y';
        $parsed = \DateTimeImmutable::createFromFormat('!' . $format, trim($value));
        if ($parsed !== false && $parsed->getLastErrors() === ['warning_count' => 0, 'error_count' => 0]) {
            return $parsed->format('Y-m-d');
        }
        $fallback = date_create($value);
        if ($fallback) {
            return date_format($fallback, 'Y-m-d');
        }
        return $default;
    }

    private function defaultToDate(OEGlobalsBag $globals): string
    {
        $ptkr_end_date = $this->str($globals->get('ptkr_end_date'));
        if (str_starts_with($ptkr_end_date, 'Y')) {
            $ptkr_time = (int) substr($ptkr_end_date, 1, 1);
            $ptkr_future_time = mktime(0, 0, 0, (int) date('m'), (int) date('d'), (int) date('Y') + $ptkr_time);
        } elseif (str_starts_with($ptkr_end_date, 'M')) {
            $ptkr_time = (int) substr($ptkr_end_date, 1, 1);
            $ptkr_future_time = mktime(0, 0, 0, (int) date('m') + $ptkr_time, (int) date('d'), (int) date('Y'));
        } elseif (str_starts_with($ptkr_end_date, 'D')) {
            $ptkr_time = (int) substr($ptkr_end_date, 1, 1);
            $ptkr_future_time = mktime(0, 0, 0, (int) date('m'), (int) date('d') + $ptkr_time, (int) date('Y'));
        } else {
            $ptkr_future_time = mktime(0, 0, 0, (int) date('m') + 3, (int) date('d'), (int) date('Y'));
        }
        return date('Y-m-d', $ptkr_future_time !== false ? $ptkr_future_time : time());
    }

    /**
     * @return array<int,string>
     */
    private function facilityNamesForRows(): array
    {
        $map = [];
        foreach (QueryUtils::fetchRecords("SELECT id, name FROM facility WHERE service_location != 0") as $facrow) {
            $map[$this->int($facrow['id'] ?? 0)] = $this->str($facrow['name'] ?? null);
        }
        return $map;
    }

    /**
     * @return array<int,string>
     */
    private function providerNamesForRows(): array
    {
        $map = [];
        foreach (QueryUtils::fetchRecords("SELECT id, fname, lname, suffix FROM users WHERE authorized != 0 AND active = 1 ORDER BY lname, fname") as $prov) {
            $fname = $this->str($prov['fname'] ?? '');
            $name = ($fname !== '' ? $fname[0] : '') . " " . $this->str($prov['lname'] ?? '');
            if ($this->str($prov['suffix'] ?? null) !== '') {
                $name .= ', ' . $this->str($prov['suffix'] ?? null);
            }
            $map[$this->int($prov['id'] ?? 0)] = $name;
        }
        return $map;
    }

    /**
     * @param array<int|string,mixed> $recall
     * @param array<int,string> $facilityNames
     * @param array<int,string> $providerNames
     * @return array<string,mixed>|null
     */
    private function buildRecallRow(
        array $recall,
        array $facilityNames,
        array $providerNames,
        string $rcb_facility,
        int $facilityCount,
        int $providerCount,
        OEGlobalsBag $globals
    ): ?array {
        // Auto-delete recall if appointment was made within 90 days of recall date and more than 16 hours ago
        $apptCheckRows = QueryUtils::fetchRecords(
            "SELECT pc_eid FROM openemr_postcalendar_events
             WHERE pc_eventDate >= CURDATE()
             AND pc_pid = ?
             AND pc_eventDate > (? - INTERVAL 90 DAY)
             AND pc_time > (CURDATE() - INTERVAL 16 HOUR)",
            [$recall['r_pid'], $recall['r_eventDate']]
        );
        $apptCheck = $apptCheckRows[0] ?? null;
        if ($apptCheck) {
            $this->recallService->deleteRecallByPidOrId(
                is_int($recall['r_pid']) ? $recall['r_pid'] : (is_numeric($recall['r_pid']) ? (int) $recall['r_pid'] : null),
                is_int($recall['r_ID']) ? $recall['r_ID'] : (is_numeric($recall['r_ID']) ? (int) $recall['r_ID'] : null)
            );
            return null;
        }

        $lastVisitRows = QueryUtils::fetchRecords(
            "SELECT cal.pc_eventDate,pat.DOB FROM openemr_postcalendar_events AS cal JOIN patient_data AS pat ON cal.pc_pid=pat.pid WHERE cal.pc_pid =? ORDER BY cal.pc_eventDate DESC LIMIT 1",
            [$recall['r_pid']]
        );
        $lastVisit = $lastVisitRows[0] ?? [];
        $dob = $this->str($lastVisit['DOB'] ?? '');
        if ($dob === '') {
            $dobRows = QueryUtils::fetchRecords("SELECT DOB FROM patient_data WHERE `pid` = ?", [$recall['r_pid']]);
            $dob = $this->str($dobRows[0]['DOB'] ?? '');
        }

        $providerId = $this->int($recall['r_provider'] ?? 0);
        $facilityId = $this->int($recall['r_facility'] ?? 0);
        $providerName = $providerNames[$providerId] ?? '';
        if (strlen($providerName) > 14) {
            $providerName = substr($providerName, 0, 14) . "...";
        }
        $facilityName = $facilityNames[$facilityId] ?? '';
        if (strlen($facilityName) > 20) {
            $facilityName = substr($facilityName, 0, 17) . "...";
        }

        $phoneAllowed = ($this->str($recall['phone_cell'] ?? null) !== '' || $this->str($recall['phone_home'] ?? null) !== '') && (($recall['hipaa_voice'] ?? '') !== 'NO');
        $smsAllowed = $this->str($recall['phone_cell'] ?? null) !== '' && (($recall['hipaa_allowsms'] ?? '') !== 'NO');
        $emailAllowed = $this->str($recall['email'] ?? null) !== '' && (($recall['hipaa_allowemail'] ?? '') !== 'NO');

        return [
            'pid' => $recall['r_pid'],
            'rid' => $recall['r_ID'],
            'pname' => $this->str($recall['fname'] ?? '') . ' ' . $this->str($recall['lname'] ?? ''),
            'fname' => $this->str($recall['fname'] ?? ''),
            'lname' => $this->str($recall['lname'] ?? ''),
            'event_date' => $this->str($recall['r_eventDate'] ?? ''),
            'reason' => $this->str($recall['r_reason'] ?? ''),
            'provider_id' => $providerId,
            'facility_id' => $facilityId,
            'provider_name' => $providerName,
            'facility_name' => $facilityName,
            'show_provider' => $providerCount > 1 && $providerName !== '',
            'show_facility' => $facilityCount > 1 && $rcb_facility === '' && $facilityName !== '',
            'last_visit' => $this->str($lastVisit['pc_eventDate'] ?? ''),
            'dob' => $dob,
            'age' => RecallService::getAge($dob),
            'phone_cell' => $this->str($recall['phone_cell'] ?? ''),
            'phone_home' => $this->str($recall['phone_home'] ?? ''),
            'email' => $this->str($recall['email'] ?? ''),
            'phone_allowed' => $phoneAllowed,
            'sms_allowed' => $smsAllowed,
            'email_allowed' => $emailAllowed,
            'actions_html' => $this->getRecallActionsHtml($this->int($recall['r_pid'] ?? 0)),
        ];
    }

    /**
     * Get recall board actions HTML for a patient.
     */
    public function getRecallActionsHtml(int $pid): string
    {
        $sql = "SELECT msg_type, msg_date, msg_extra_text, msg_reply
            FROM recall_board_actions
            WHERE msg_pc_eid = ?
            ORDER BY msg_date DESC";

        $results = QueryUtils::fetchRecords($sql, ['recall_' . $pid]);

        $actions = [];
        foreach ($results as $row) {
            $type = is_string($row['msg_type'] ?? null) ? $row['msg_type'] : '';
            $msgDate = is_string($row['msg_date'] ?? null) ? $row['msg_date'] : '';
            $ts = strtotime($msgDate);
            $date = $ts !== false ? date('m/d/Y', $ts) : '';
            $time = $ts !== false ? date('g:iA', $ts) : '';
            $extraText = is_string($row['msg_extra_text'] ?? null) ? $row['msg_extra_text'] : '';
            $userId = $row['msg_reply'] ?? null;

            $userName = '';
            if ($userId && is_numeric($userId)) {
                $userRows = QueryUtils::fetchRecords("SELECT fname, lname FROM users WHERE id = ?", [$userId]);
                $user = $userRows[0] ?? null;
                if ($user) {
                    $userName = $this->str($user['fname'] ?? '') . ' ' . $this->str($user['lname'] ?? '');
                }
            }

            if ($type === 'postcards') {
                $label = xl('Postcard');
            } elseif ($type === 'labels') {
                $label = xl('Label');
            } elseif ($type === 'phone') {
                $label = xl('Phone');
            } elseif ($type === 'notes') {
                $label = xl('Note');
            } else {
                $label = ucfirst($type);
            }

            $actionLine = '<small><b>' . text($label) . ':</b> ' . text($date) . ' @ ' . text($time);
            if ($userName !== '') {
                $actionLine .= '<br /><span style="font-size:0.9em; color:#888;">' . xlt('by') . ' ' . text(trim($userName)) . '</span>';
            }
            if (($type === 'notes' || $type === 'phone') && $extraText !== '') {
                $truncated = strlen($extraText) > 40 ? substr($extraText, 0, 37) . '...' : $extraText;
                $actionLine .= '<br /><span class="note-tooltip" style="font-style:italic; color:#666; cursor:pointer; text-decoration:underline dotted;" '
                             . 'data-toggle="tooltip" data-placement="left" data-html="true" '
                             . 'data-template=\'<div class="tooltip" role="tooltip"><div class="arrow"></div>'
                             . '<div class="tooltip-inner" style="max-width:400px; max-height:300px; overflow-y:auto; text-align:left; white-space:pre-wrap;"></div></div>\' '
                             . 'title="' . attr($extraText) . '">'
                             . text($truncated) . '</span>';
            }
            $actionLine .= '</small>';
            $actions[] = $actionLine;
        }

        return $actions !== [] ? implode('<br />', $actions) : '';
    }
}
