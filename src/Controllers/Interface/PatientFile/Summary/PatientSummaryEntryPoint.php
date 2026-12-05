<?php

/**
 * Wires the patient's Demographics and Notes pages.
 *
 * The session, ACL, globals and legacy page helpers are read here, so the controllers take
 * typed values. Both are served from interface/patient_file/summary/demographics.php,
 * chosen by its `page` query parameter (demographics.php?page=demographics or ?page=notes).
 *
 * Both pages ask for what the Dashboard asks for: a patient in the session, patients/demo,
 * and no veto from a PatientDemographics ViewEvent listener.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Controllers\Interface\PatientFile\Summary;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\Summary\PageRenderEvent;
use OpenEMR\Events\PatientDemographics\ViewEvent;
use OpenEMR\Menu\PatientMenuRole;
use OpenEMR\OeUI\OemrUI;
use OpenEMR\Patient\Cards\HiddenCards;
use OpenEMR\Services\EmployerService;
use OpenEMR\Services\PatientService;
use Symfony\Component\HttpFoundation\Response;

final class PatientSummaryEntryPoint
{
    /**
     * A page for the patient in the session. demographics.php has already handled set_pid
     * (and set_encounterid) by then, so a request that carries set_pid switched patients and
     * the page tells the app's patient bar, as the Dashboard does.
     *
     * @param bool $authorized whether switchRefusal() already allowed this patient, so the
     *                         checks are not made twice
     */
    public function render(PatientSummaryPage $page, bool $authorized = false): Response
    {
        $request = CurrentRequest::get();
        $switched = $request->query->has('set_pid');
        $encounterId = $request->query->getInt('set_encounterid');

        return match ($page) {
            PatientSummaryPage::Demographics => $this->demographics($switched, $encounterId, $authorized),
            PatientSummaryPage::Notes => $this->notes($switched, $encounterId, $authorized),
        };
    }

    /**
     * The refusal for a link that would switch to this patient and show the page; null when
     * it may. demographics.php asks before it switches, so a refused link leaves the session
     * on the patient and encounter the app's patient bar still shows.
     */
    public function switchRefusal(PatientSummaryPage $page, int $pid): ?Response
    {
        return self::refusal($pid, self::title($page));
    }

    /**
     * The Demographics page.
     *
     * @param bool $switched whether this request switched the session to the patient
     * @param int $encounterId the encounter the switching link opened, 0 for none
     * @param bool $authorized whether switchRefusal() already allowed this patient
     */
    public function demographics(bool $switched = false, int $encounterId = 0, bool $authorized = false): Response
    {
        $title = self::title(PatientSummaryPage::Demographics);
        $pid = PatientSessionUtil::getPid();
        $denied = $authorized ? null : self::refusal($pid, $title);
        if ($denied !== null) {
            return $denied;
        }

        $globals = OEGlobalsBag::getInstance();
        $session = SessionWrapperFactory::getInstance()->getActiveSession();

        return (new DemographicsPageController(
            ServiceContainer::getTwig(),
            self::chrome(PageRenderEvent::PAGE_DEMOGRAPHICS, $title, 'demographics', $pid, $switched ? self::patientSwitch($pid, $encounterId) : null),
            $pid,
            self::demographicsRecords($pid),
            $globals->getKernel()->getEventDispatcher(),
            CurrentRequest::get(),
            $globals,
            AclMain::aclCheckCore(...),
            AclMain::aclCheckCore('admin', 'super'),
            $globals->getBoolean('right_justify_labels_demographics') && $session->get('language_direction') === 'ltr',
            CsrfUtils::collectCsrfToken(session: $session),
            self::captured(static function () use ($globals): void {
                require $globals->getSrcDir() . '/options.js.php';
            }),
            HiddenCards::forSite(),
            CardView::initiallyCollapsed(...),
        ))->render();
    }

    /**
     * The Notes page.
     *
     * @param bool $switched whether this request switched the session to the patient
     * @param int $encounterId the encounter the switching link opened, 0 for none
     * @param bool $authorized whether switchRefusal() already allowed this patient
     */
    public function notes(bool $switched = false, int $encounterId = 0, bool $authorized = false): Response
    {
        $title = self::title(PatientSummaryPage::Notes);
        $pid = PatientSessionUtil::getPid();
        $denied = $authorized ? null : self::refusal($pid, $title);
        if ($denied !== null) {
            return $denied;
        }

        $globals = OEGlobalsBag::getInstance();

        return (new NotesPageController(
            ServiceContainer::getTwig(),
            self::chrome(PageRenderEvent::PAGE_NOTES, $title, 'notes', $pid, $switched ? self::patientSwitch($pid, $encounterId) : null),
            $pid,
            $globals->getKernel()->getEventDispatcher(),
            $globals,
            AclMain::aclCheckCore(...),
            CsrfUtils::collectCsrfToken(session: SessionWrapperFactory::getInstance()->getActiveSession()),
            HiddenCards::forSite(),
            CardView::initiallyCollapsed(...),
        ))->render();
    }

    /**
     * The page's title.
     */
    private static function title(PatientSummaryPage $page): string
    {
        return match ($page) {
            PatientSummaryPage::Demographics => xl('Demographics'),
            PatientSummaryPage::Notes => xl('Notes'),
        };
    }

    /**
     * The refusal for a request without a patient, without patients/demo, or that a
     * ViewEvent listener turns down; null when the page may be shown.
     */
    private static function refusal(int $pid, string $title): ?Response
    {
        if ($pid < 1) {
            return AccessDeniedHelper::createDeniedResponse('No patient selected.', $title);
        }
        if (!AclMain::aclCheckCore('patients', 'demo')) {
            return AccessDeniedHelper::createDeniedResponse('ACL check failed for patient demographics.', $title);
        }
        $viewEvent = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()
            ->dispatch(new ViewEvent($pid), ViewEvent::EVENT_HANDLE);
        if (!$viewEvent->authorized()) {
            return AccessDeniedHelper::createDeniedResponse('Patient view refused by a ViewEvent listener.', $title);
        }

        return null;
    }

    /**
     * The OemrUI container class and below-container script, the patient menu with the
     * OemrUI heading controls at its end, and what PageRenderEvent listeners add around the
     * cards. The menu names the section, so the title is only
     * a screen-reader heading. The pages share the Dashboard's expand setting, so the width
     * stays the same when moving between them.
     */
    private static function chrome(string $pageId, string $title, string $menuId, int $pid, ?PatientSwitch $patientSwitch): PatientPageChrome
    {
        $layout = new OemrUI([
            'page_id' => $pageId,
            'heading_title' => $title,
            'include_patient_name' => true,
            'expandable' => true,
            'expandable_files' => ['demographics_xpd'],
            'action' => '',
            'action_title' => '',
            'action_href' => '',
            'show_help_icon' => false,
            'help_file_name' => '',
        ]);

        return new PatientPageChrome(
            $layout->oeContainer(),
            self::captured(static fn() => (new PatientMenuRole())->displayHorizNavBarMenu($layout->tabRowControls(), $menuId, $layout->screenReaderHeading())),
            self::captured($layout->oeBelowContainerDiv(...)),
            self::pageHook(PageRenderEvent::EVENT_BEFORE_CARDS, $pageId, $pid),
            self::pageHook(PageRenderEvent::EVENT_AFTER_CARDS, $pageId, $pid),
            $patientSwitch,
        );
    }

    /**
     * What PageRenderEvent listeners echo at one place on the page.
     */
    private static function pageHook(string $eventName, string $pageId, int $pid): string
    {
        $dispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();

        return self::captured(static function () use ($dispatcher, $eventName, $pageId, $pid): void {
            $dispatcher->dispatch(new PageRenderEvent($pageId, $pid), $eventName);
        });
    }

    /**
     * What the app's patient bar needs after a switch to this patient: what the Dashboard's
     * setMyPatient() passes to left_nav. The opened encounter only counts if it is this
     * patient's.
     */
    private static function patientSwitch(int $pid, int $encounterId): PatientSwitch
    {
        $patient = getPatientData($pid, "fname, lname, pubpid, DATE_FORMAT(DOB,'%Y-%m-%d') as DOB_YMD");
        $text = static fn(string $key): string => is_string($patient[$key] ?? null) ? $patient[$key] : '';
        $dob = $text('DOB_YMD');
        $deceased = is_patient_deceased($pid);
        $deathDate = is_array($deceased) && is_string($deceased['date_deceased'] ?? null) ? $deceased['date_deceased'] : '';
        $dobLabel = ' ' . xl('DOB') . ': ' . self::shortDate($dob) . ' '
            . ($deathDate === ''
                ? xl('Age') . ': ' . self::text(getPatientAgeDisplay($dob))
                : xl('Age at death') . ': ' . self::text(oeFormatAge($dob, $deathDate)));

        $encounters = [];
        $rows = QueryUtils::fetchRecords(
            "SELECT fe.encounter, fe.date, c.pc_catname FROM form_encounter AS fe"
            . " LEFT JOIN openemr_postcalendar_categories AS c ON fe.pc_catid = c.pc_catid"
            . " WHERE fe.pid = ? ORDER BY fe.date DESC",
            [$pid]
        );
        foreach ($rows as $row) {
            $id = $row['encounter'] ?? null;
            $date = $row['date'] ?? null;
            if (!is_numeric($id) || !is_string($date)) {
                continue;
            }
            $category = $row['pc_catname'] ?? null;
            $encounters[] = [
                'id' => (int) $id,
                'date' => self::shortDate(substr($date, 0, 10)),
                'category' => xl_appt_category(is_string($category) ? $category : ''),
            ];
        }

        $encounter = null;
        if ($encounterId > 0) {
            $date = QueryUtils::fetchSingleValue(
                "SELECT `date` FROM form_encounter WHERE encounter = ? AND pid = ?",
                'date',
                [$encounterId, $pid]
            );
            if (is_string($date)) {
                $encounter = ['id' => $encounterId, 'date' => self::shortDate(substr($date, 0, 10))];
            }
        }

        return new PatientSwitch(
            $pid,
            $text('fname') . ' ' . $text('lname'),
            $text('pubpid'),
            $dobLabel,
            (new PatientService())->hasPictureForPid($pid),
            $encounters,
            $encounter,
        );
    }

    /**
     * A Y-m-d date in the site's display format.
     */
    private static function shortDate(string $ymd): string
    {
        return self::text(oeFormatShortDate($ymd));
    }

    /**
     * What an untyped legacy formatter returned, as text: a string as is, a number (an age in
     * years) as digits, anything else as ''.
     */
    private static function text(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) ? $value : '';
    }

    /**
     * The patient, employer and primary insurance records the Demographics page shows.
     */
    private static function demographicsRecords(int $pid): DemographicsRecords
    {
        $patient = getPatientData($pid, "*, DATE_FORMAT(DOB,'%Y-%m-%d') as DOB_YMD");
        $insuranceRow = getInsuranceData(
            $pid,
            'primary',
            "copay,
            provider,
            DATE_FORMAT(`date`,'%Y-%m-%d') as effdate,
            DATE_FORMAT(`date_end`,'%Y-%m-%d') as effdate_end"
        );
        $primaryInsurance = is_array($insuranceRow) ? $insuranceRow : false;
        $insuranceCompany = '';
        $provider = $primaryInsurance !== false ? ($primaryInsurance['provider'] ?? null) : null;
        if (is_scalar($provider) && $provider !== '' && $provider !== '0' && $provider !== 0) {
            // The provider, in case there is an insurance record with no company assigned.
            $company = getInsuranceProvider($provider);
            $insuranceCompany = is_string($company) ? $company : '';
        }

        return new DemographicsRecords(
            $patient,
            (new EmployerService())->getMostRecentEmployerData($pid),
            $primaryInsurance,
            $insuranceCompany,
        );
    }

    /**
     * What a helper echoes.
     */
    private static function captured(callable $echo): string
    {
        ob_start();
        $echo();
        $output = ob_get_clean();

        return is_string($output) ? $output : '';
    }
}
