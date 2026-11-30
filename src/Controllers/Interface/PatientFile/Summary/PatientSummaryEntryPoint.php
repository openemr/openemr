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
use Symfony\Component\HttpFoundation\Response;

final class PatientSummaryEntryPoint
{
    public function render(PatientSummaryPage $page): Response
    {
        return match ($page) {
            PatientSummaryPage::Demographics => $this->demographics(),
            PatientSummaryPage::Notes => $this->notes(),
        };
    }

    /**
     * The Demographics page.
     */
    public function demographics(): Response
    {
        $title = xl('Demographics');
        $pid = PatientSessionUtil::getPid();
        $denied = self::refusal($pid, $title);
        if ($denied !== null) {
            return $denied;
        }

        $globals = OEGlobalsBag::getInstance();
        $session = SessionWrapperFactory::getInstance()->getActiveSession();

        return (new DemographicsPageController(
            ServiceContainer::getTwig(),
            self::chrome(PageRenderEvent::PAGE_DEMOGRAPHICS, $title, 'demographics', $pid),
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
     */
    public function notes(): Response
    {
        $title = xl('Notes');
        $pid = PatientSessionUtil::getPid();
        $denied = self::refusal($pid, $title);
        if ($denied !== null) {
            return $denied;
        }

        $globals = OEGlobalsBag::getInstance();

        return (new NotesPageController(
            ServiceContainer::getTwig(),
            self::chrome(PageRenderEvent::PAGE_NOTES, $title, 'notes', $pid),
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
    private static function chrome(string $pageId, string $title, string $menuId, int $pid): PatientPageChrome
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
