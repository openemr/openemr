<?php

/**
 * Contains all of the Weno global settings and configuration
 *
 * @package   openemr
 * @link      https://www.open-emr.org
 * @author    Kofi Appiah <kkappiah@medsov.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2023 Omega Systems Group <https://omegasystemsgroup.com/>
 * @copyright Copyright (c) 2024 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Modules\WenoModule;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Http\RequestTerminator;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Globals\GlobalsInitializedEvent;
use OpenEMR\Events\Patient\PatientBeforeCreatedAuxEvent;
use OpenEMR\Events\Patient\PatientUpdatedEventAux;
use OpenEMR\Events\PatientDemographics\RenderEvent as pRenderEvent;
use OpenEMR\Events\PatientDemographics\RenderPharmacySectionEvent;
use OpenEMR\Menu\MenuEvent;
use OpenEMR\Modules\WenoModule\Services\ModuleService;
use OpenEMR\Modules\WenoModule\Services\SelectedPatientPharmacy;
use OpenEMR\Services\Globals\GlobalSetting;
use OpenEMR\Services\Utils\SQLUpgradeService;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

class Bootstrap
{
    const MODULE_MENU_NAME = "Weno";

    /**
     * The OpenEMR Twig Environment
     *
     * @var Environment
     */
    private $twig;

    private readonly WenoGlobalConfig $globalsConfig;

    private readonly LoggerInterface $logger;

    private readonly string $modulePath;

    private readonly SelectedPatientPharmacy $selectedPatientPharmacy;
    public string $installPath;
    /**
     * @var mixed|string
     */
    public mixed $isWenoUser;
    public bool $isAuthorized;
    public bool $isConfigured = false;

    /**
     * @param EventDispatcherInterface $eventDispatcher The object responsible for sending and subscribing to events through the OpenEMR system
     */
    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        ?LoggerInterface $logger = null,
        private readonly RequestTerminator $terminator = new RequestTerminator(),
    ) {
        $this->installPath = OEGlobalsBag::getInstance()->getWebRoot() . "/interface/modules/custom_modules/oe-module-weno";
        $this->globalsConfig = new WenoGlobalConfig();
        $this->modulePath = dirname(__DIR__);
        $this->logger = $logger ?? ServiceContainer::getLogger();
        $this->selectedPatientPharmacy = new SelectedPatientPharmacy();
        $this->isWenoUser = !empty($this->isWenoUser());
        // Without a signed-in user (API, portal, background services) the ACL check can only
        // deny, so skip its queries.
        $authUser = SessionWrapperFactory::getInstance()->getActiveSession()->get('authUser');
        $this->isAuthorized = is_string($authUser) && $authUser !== '' && AclMain::aclCheckCore('patients', 'rx');
    }

    public function subscribeToEvents(): void
    {
        $modService = new ModuleService();
        // let Admin configure Weno if module is not configured.
        $this->addGlobalSettings();
        $this->isConfigured = $modService->isWenoConfigured();

        // Always register demographics pharmacy hooks so the UI can render diagnostics
        // explaining which gate is failing instead of silently hiding the selector.
        $this->demographicsSelectorEvents();
        $this->demographicsDisplaySelectedEvents();

        if (!$this->isConfigured) {
            return;
        }
        $this->registerMenuItems();
        $this->registerDemographicsEvents();
        $this->patientSaveEvents();
        $this->patientUpdateEvents();
        $modService::setModuleState('oe-module-weno', '1', '0');
    }

    public function getTwig(): Environment
    {
        return $this->twig;
    }

    public function addGlobalWenoSettings(GlobalsInitializedEvent $event): void
    {
        if (!$this->isWenoUser) {
            return;
        }
        $settings = $this->globalsConfig->getGlobalSettingSectionConfiguration();

        $userMode = (array_key_exists('mode', $_GET) && $_GET['mode'] == 'user');

        $service = $event->getGlobalsService();
        $service->addUserSpecificTab(self::MODULE_MENU_NAME);

        foreach ($settings as $key => $config) {
            $value = OEGlobalsBag::getInstance()->get($key) ?? $config['default'];
            if ($userMode) {
                $service->appendToSection(
                    self::MODULE_MENU_NAME,
                    $key,
                    new GlobalSetting(
                        xlt($config['title']),
                        $config['type'],
                        $value,
                        xlt($config['description']),
                        $config['user_setting']
                    )
                );
            } else {
                if ($config['user_setting']) {
                    continue;
                }
                $service->appendToSection(
                    self::MODULE_MENU_NAME,
                    $key,
                    new GlobalSetting(
                        xlt($config['title']),
                        $config['type'],
                        $value,
                        xlt($config['description']),
                        $config['user_setting']
                    )
                );
            }
        }
    }

    public function registerDemographicsEvents(): void
    {
        $this->eventDispatcher->addListener(pRenderEvent::EVENT_SECTION_LIST_RENDER_BEFORE, $this->renderWenoSection(...));
    }

    public function renderWenoSection(pRenderEvent $event): void
    {
        if (!$this->isAuthorized) {
            return;
        }

        $path = __DIR__;
        $path = str_replace("src", "templates", $path);
        $pid = $event->getPid();
        ?>
        <section class="card mb-2">
            <?php
            // Weno expand collapse widget
            $widgetTitle = self::MODULE_MENU_NAME . " " . xlt("eRx");
            $widgetLabel = "wenocard";
            $widgetButtonLabel = xl("Edit");
            $widgetButtonLink = "";
            $widgetButtonClass = "d-none";
            $linkMethod = "html";
            $bodyClass = "notab";
            $widgetAuth = false;
            $fixedWidth = false;
            $forceExpandAlways = false;

            expand_collapse_widget(
                $widgetTitle,
                $widgetLabel,
                $widgetButtonLabel,
                $widgetButtonLink,
                $widgetButtonClass,
                $linkMethod,
                $bodyClass,
                $widgetAuth,
                $fixedWidth,
                $forceExpandAlways
            );
            ?>

            <div> <?php include $path . "/weno_fragment.php"; ?> </div>
        </section>
        <?php
    }

    public function addGlobalSettings(): void
    {
        $this->eventDispatcher->addListener(GlobalsInitializedEvent::EVENT_HANDLE, $this->addGlobalWenoSettings(...));
    }

    public function registerMenuItems(): void
    {
        $this->eventDispatcher->addListener(MenuEvent::MENU_UPDATE, $this->addCustomMenuItem(...));
    }

    public function addCustomMenuItem(MenuEvent $event): MenuEvent
    {
        $menu = $event->getMenu();
        // Top level menu
        $topMenu = new \stdClass();
        $topMenu->requirement = 0;
        $topMenu->target = 'adm0';
        $topMenu->menu_id = 'adm';
        $topMenu->label = xl("Weno eRx Tools");
        $topMenu->icon = "fa-caret-right";
        $topMenu->children = [];
        $topMenu->acl_req = ["admin", "super"];
        $topMenu->global_req = ["weno_rx_enable"];
        // Prescription Log
        $menuItem = new \stdClass();
        $menuItem->requirement = 0;
        $menuItem->target = 'rep';
        $menuItem->menu_id = 'rep0';
        $menuItem->label = xl("Weno Prescription Log");
        $menuItem->url = "/interface/modules/custom_modules/oe-module-weno/templates/rxlogmanager.php";
        $menuItem->children = [];
        $menuItem->acl_req = ["patients", "rx"];
        $menuItem->global_req = ["weno_rx_enable"];
        // Weno log
        $dlMenu = new \stdClass();
        $dlMenu->requirement = 0;
        $dlMenu->target = 'adm1';
        $dlMenu->menu_id = 'adm';
        $dlMenu->label = xl("Weno Downloads Management");
        $dlMenu->url = "/interface/modules/custom_modules/oe-module-weno/templates/download_log_viewer.php";
        $dlMenu->children = [];
        $dlMenu->acl_req = ["admin", "super"];
        $dlMenu->global_req = ["weno_rx_enable"];
        // Weno Setup
        $setupMenu = new \stdClass();
        $setupMenu->requirement = 0;
        $setupMenu->target = 'adm0';
        $setupMenu->menu_id = 'adm';
        $setupMenu->label = xl("Weno eRx Service Setup");
        $setupMenu->url = "/interface/modules/custom_modules/oe-module-weno/templates/weno_setup.php";
        $setupMenu->children = [];
        $setupMenu->acl_req = ["admin", "super"];
        $setupMenu->global_req = ["weno_rx_enable"];
        // Background Services
        $serviceMenu = new \stdClass();
        $serviceMenu->requirement = 0;
        $serviceMenu->target = 'rpt0';
        $serviceMenu->menu_id = 'rep';
        $serviceMenu->label = xl("Background Services (Convenience)");
        $serviceMenu->url = "/interface/reports/background_services.php";
        $serviceMenu->children = [];
        $serviceMenu->acl_req = ["admin", "super"];
        $serviceMenu->global_req = ["weno_rx_enable"];
        // Write the menu items to the menu
        foreach ($menu as $item) {
            if ($item->menu_id == 'admimg') {
                $item->children[] = $topMenu;
                foreach ($item->children as $other) {
                    if ($other->label == 'Weno eRx Tools') {
                        $other->children[] = $dlMenu;
                        $other->children[] = $setupMenu;
                        $other->children[] = $serviceMenu;
                        break;
                    }
                }
            }
            if ($item->menu_id == 'repimg') {
                foreach ($item->children as $clientReport) {
                    if ($clientReport->label == 'Clients') {
                        if (!$this->isWenoUser) {
                            continue;
                        }
                        $clientReport->children[] = $menuItem;
                        break;
                    }
                }
            }
        }

        $event->setMenu($menu);

        return $event;
    }

    public function demographicsSelectorEvents(): void
    {
        $this->eventDispatcher->addListener(RenderPharmacySectionEvent::RENDER_AFTER_PHARMACY_SECTION, $this->renderWenoPharmacySelector(...));
    }

    public function renderWenoPharmacySelector(): void
    {
        $wenoDiagnostics = [
            'configured' => $this->isConfigured,
            'user' => !empty($this->isWenoUser),
            'acl' => $this->isAuthorized,
        ];

        include_once $this->modulePath . '/templates/pharmacy_list_form.php';
    }

    public function demographicsDisplaySelectedEvents(): void
    {
        $this->eventDispatcher->addListener(RenderPharmacySectionEvent::RENDER_AFTER_SELECTED_PHARMACY_SECTION, $this->renderSelectedWenoPharmacies(...));
    }

    public function renderSelectedWenoPharmacies(): void
    {
        echo "<br>";
        include_once $this->modulePath . '/templates/pharmacy_list_display.php';
    }

    public function patientSaveEvents(): void
    {
        $this->eventDispatcher->addListener(PatientBeforeCreatedAuxEvent::EVENT_HANDLE, $this->persistPatientWenoPharmacies(...));
    }

    public function persistPatientWenoPharmacies(PatientBeforeCreatedAuxEvent $event): void
    {
        $patientData = $event->getPatientData();
        try {
            $this->selectedPatientPharmacy->prepSelectedPharmacy($patientData);
        } catch (SqlQueryException $e) {
            // The patient exists by now; the history and insurance are saved after this event.
            $this->endFailedSave($e, xlt('The patient was created, but the pharmacy, history and insurance were not saved. Please open the new patient chart to add them instead of creating the patient again.'), $event->unsavedContactNotice);
        }
    }

    public function patientUpdateEvents(): void
    {
        $this->eventDispatcher->addListener(PatientUpdatedEventAux::EVENT_HANDLE, $this->updatePatientWenoPharmacies(...));
    }

    public function updatePatientWenoPharmacies(PatientUpdatedEventAux $event): void
    {
        $updatedPatientData = $event->getUpdatedPatientData();
        try {
            $this->selectedPatientPharmacy->prepForUpdatePharmacy($updatedPatientData);
        } catch (SqlQueryException $e) {
            // demographics_save.php catches whatever a listener throws and shows the chart as if
            // everything was saved, so end the request here.
            $this->endFailedSave($e, xlt('The pharmacy selection was not saved. Please open the patient chart again and retry.'), $event->unsavedContactNotice);
        }
    }

    private function endFailedSave(SqlQueryException $e, string $message, string $unsavedContactNotice): never
    {
        $this->logger->error('Failed to save the Weno pharmacy selection', ['exception' => $e]);
        // The page can't show its own notice once the request ends here.
        $contactMessage = $unsavedContactNotice === '' ? '' : '<br>' . nl2br(text($unsavedContactNotice));
        $this->terminator->error(Response::HTTP_INTERNAL_SERVER_ERROR, $message . $contactMessage);
    }

    public function isWenoUser()
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $id = $session->get('authUserID') ?? '';
        if ($id === '') {
            // No signed-in user, so no users row can match.
            return '';
        }
        // get the Weno User id from the user table (weno_prov_id)
        $provider = sqlQuery("SELECT weno_prov_id FROM users WHERE id = ?", [$id]);

        return $provider['weno_prov_id'] ?? '';
    }

    public function moduleSqlUpgrade(string $installScript): bool
    {
        try {
            $fileName = basename($installScript);
            $dir = dirname($installScript);
            $sqlUpgradeService = new SQLUpgradeService();
            $sqlUpgradeService->setThrowExceptionOnError(true);
            $sqlUpgradeService->setRenderOutputToScreen(false);
            $sqlUpgradeService->upgradeFromSqlFile($fileName, $dir);
            return true;
        } catch (SqlQueryException $exception) {
            $this->logger->error(
                'Weno module SQL upgrade failed',
                ['exception' => $exception, 'statement' => $exception->getSqlStatement()]
            );
            return false;
        }
    }
}
