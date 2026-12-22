<?php

/**
 * OpenPGP Bootstrap registers feature listeners only when settings are on
 * and a crypto backend is available.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace {
    $openPgpSrc = dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-openpgp/src/';
    if (!is_dir($openPgpSrc)) {
        throw new RuntimeException('OpenPGP module source not found at ' . $openPgpSrc);
    }
    spl_autoload_register(static function (string $class) use ($openPgpSrc): void {
        $prefix = 'OpenEMR\\Modules\\OpenPgp\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $file = $openPgpSrc . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

namespace OpenEMR\Tests\Isolated\Modules\OpenPgp {

    use OpenEMR\Events\ESign\ESignSignedEvent;
    use OpenEMR\Events\ESign\ESignVerifyEvent;
    use OpenEMR\Events\Globals\GlobalsInitializedEvent;
    use OpenEMR\Events\PatientDemographics\ViewEvent;
    use OpenEMR\Events\PatientDocuments\DocumentIntegrityCheckEvent;
    use OpenEMR\Events\PatientDocuments\PatientDocumentBeforeEmailEvent;
    use OpenEMR\Events\PatientDocuments\PatientDocumentCreatedEvent;
    use OpenEMR\Events\PatientDocuments\PatientDocumentEvent;
    use OpenEMR\Events\PatientSelect\PatientSelectFilterEvent;
    use OpenEMR\Modules\OpenPgp\Bootstrap;
    use OpenEMR\Modules\OpenPgp\Crypto\CryptoBackendDetector;
    use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;
    use Symfony\Component\EventDispatcher\EventDispatcher;

    #[Group('isolated')]
    final class BootstrapListenerRegistrationTest extends TestCase
    {
        public function testAllSettingsOffRegistersZeroFeatureListeners(): void
        {
            $dispatcher = new EventDispatcher();
            $settings = OpenPgpModuleSettings::fromArray([]);
            $bootstrap = new Bootstrap($dispatcher, $settings, CryptoBackendDetector::alwaysAvailable());
            $bootstrap->subscribeToEvents();

            $this->assertCount(1, $dispatcher->getListeners(GlobalsInitializedEvent::EVENT_HANDLE));
            $this->assertSame(0, $this->countFeatureListeners($dispatcher));
            $this->assertSame([], $dispatcher->getListeners(ViewEvent::EVENT_HANDLE));
            $this->assertSame([], $dispatcher->getListeners(PatientSelectFilterEvent::EVENT_HANDLE));
        }

        public function testSignDocumentsOnRegistersOnlyCreatedListener(): void
        {
            $dispatcher = new EventDispatcher();
            $settings = OpenPgpModuleSettings::fromArray([
                OpenPgpModuleSettings::SIGN_DOCUMENTS => '1',
            ]);
            $bootstrap = new Bootstrap($dispatcher, $settings, CryptoBackendDetector::alwaysAvailable());
            $bootstrap->subscribeToEvents();

            $this->assertCount(1, $dispatcher->getListeners(PatientDocumentCreatedEvent::EVENT_NAME));
            $this->assertSame([], $dispatcher->getListeners(ESignSignedEvent::EVENT_NAME));
            $this->assertSame([], $dispatcher->getListeners(PatientDocumentBeforeEmailEvent::EVENT_NAME));
            $this->assertSame([], $dispatcher->getListeners(Bootstrap::EVENT_TRANSFER_UI));
        }

        public function testNoBackendRegistersNoFeatureListenersEvenWhenSettingsOn(): void
        {
            $dispatcher = new EventDispatcher();
            $settings = OpenPgpModuleSettings::fromArray([
                OpenPgpModuleSettings::SIGN_DOCUMENTS => '1',
                OpenPgpModuleSettings::TRANSFER_ENABLED => '1',
                OpenPgpModuleSettings::EMAIL_ENCRYPT => '1',
                OpenPgpModuleSettings::ESIGN_ENABLED => '1',
                OpenPgpModuleSettings::SHOW_VERIFICATION => '1',
            ]);
            $bootstrap = new Bootstrap($dispatcher, $settings, CryptoBackendDetector::neverAvailable());
            $bootstrap->subscribeToEvents();

            $this->assertFalse($settings->featuresAllowed(false));
            $this->assertCount(1, $dispatcher->getListeners(GlobalsInitializedEvent::EVENT_HANDLE));
            $this->assertSame([], $dispatcher->getListeners(PatientDocumentCreatedEvent::EVENT_NAME));
            $this->assertSame([], $dispatcher->getListeners(ESignSignedEvent::EVENT_NAME));
            $this->assertSame([], $dispatcher->getListeners(DocumentIntegrityCheckEvent::EVENT_NAME));
            $this->assertCount(1, $dispatcher->getListeners(PatientDocumentBeforeEmailEvent::EVENT_NAME));
            $this->assertCount(1, $dispatcher->getListeners(Bootstrap::EVENT_TRANSFER_UI));
        }

        public function testUnavailableBackendStillBlocksPlainEmailWhenPolicyOn(): void
        {
            $dispatcher = new EventDispatcher();
            $settings = OpenPgpModuleSettings::fromArray([
                OpenPgpModuleSettings::EMAIL_ENCRYPT => '1',
                OpenPgpModuleSettings::BLOCK_PLAIN_EMAIL => '1',
            ]);
            $bootstrap = new Bootstrap($dispatcher, $settings, CryptoBackendDetector::neverAvailable());
            $bootstrap->subscribeToEvents();

            $event = new PatientDocumentBeforeEmailEvent(
                'nobody@example.com',
                1,
                'plain',
                'a.pdf',
                'application/pdf',
                'note',
                'Pat',
            );
            $dispatcher->dispatch($event, PatientDocumentBeforeEmailEvent::EVENT_NAME);
            $this->assertTrue($event->isCancelled());
        }

        public function testWotOnRegistersPatientAccessListeners(): void
        {
            $dispatcher = new EventDispatcher();
            $settings = OpenPgpModuleSettings::fromArray([
                OpenPgpModuleSettings::WOT_ENABLED => '1',
            ]);
            $bootstrap = new Bootstrap($dispatcher, $settings, CryptoBackendDetector::alwaysAvailable());
            $bootstrap->subscribeToEvents();

            $this->assertCount(1, $dispatcher->getListeners(ViewEvent::EVENT_HANDLE));
            $this->assertCount(1, $dispatcher->getListeners(PatientSelectFilterEvent::EVENT_HANDLE));
        }

        public function testShowVerificationRegistersIntegrityVerifyAndAnchor(): void
        {
            $dispatcher = new EventDispatcher();
            $settings = OpenPgpModuleSettings::fromArray([
                OpenPgpModuleSettings::SHOW_VERIFICATION => '1',
            ]);
            $bootstrap = new Bootstrap($dispatcher, $settings, CryptoBackendDetector::alwaysAvailable());
            $bootstrap->subscribeToEvents();

            $this->assertCount(1, $dispatcher->getListeners(DocumentIntegrityCheckEvent::EVENT_NAME));
            $this->assertCount(1, $dispatcher->getListeners(ESignVerifyEvent::EVENT_NAME));
            $this->assertCount(1, $dispatcher->getListeners(PatientDocumentEvent::ACTIONS_RENDER_ANCHOR));
            $this->assertSame([], $dispatcher->getListeners(PatientDocumentCreatedEvent::EVENT_NAME));
        }

        private function countFeatureListeners(EventDispatcher $dispatcher): int
        {
            $featureEvents = [
                PatientDocumentCreatedEvent::EVENT_NAME,
                ESignSignedEvent::EVENT_NAME,
                DocumentIntegrityCheckEvent::EVENT_NAME,
                ESignVerifyEvent::EVENT_NAME,
                PatientDocumentBeforeEmailEvent::EVENT_NAME,
                PatientDocumentEvent::ACTIONS_RENDER_ANCHOR,
                Bootstrap::EVENT_TRANSFER_UI,
            ];
            $count = 0;
            foreach ($featureEvents as $eventName) {
                $count += count($dispatcher->getListeners($eventName));
            }
            return $count;
        }
    }
}
