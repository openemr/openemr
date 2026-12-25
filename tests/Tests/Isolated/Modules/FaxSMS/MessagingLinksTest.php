<?php

/**
 * Isolated tests for the links the Fax/SMS module supplies to core's messaging events
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\FaxSMS;

use Composer\Autoload\ClassLoader;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Events\Messaging\FaxAttachmentViewEvent;
use OpenEMR\Events\Messaging\ServiceInboxEvent;
use OpenEMR\Modules\FaxSMS\BootstrapService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The module's namespace is registered by the module loader at runtime, so
 * the test registers it before naming a module class.
 */
final class MessagingLinksTest extends TestCase
{
    private const MODULE_URL = '/openemr/interface/modules/custom_modules/oe-module-faxsms';

    /**
     * @codeCoverageIgnore Fixture wiring; runs before coverage attribution.
     */
    public static function setUpBeforeClass(): void
    {
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4(
            'OpenEMR\\Modules\\FaxSMS\\',
            dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-faxsms/src/'
        );
    }

    public function testSuppliesOnlyTheEnabledInboxes(): void
    {
        $dispatcher = $this->dispatcherFor(faxEnabled: false, smsEnabled: true);

        $event = $dispatcher->dispatch(new ServiceInboxEvent(), ServiceInboxEvent::EVENT_NAME);

        self::assertNull($event->getFaxInboxUrl());
        self::assertSame(self::MODULE_URL . '/messageUI.php?type=sms', $event->getSmsInboxUrl());
    }

    public function testSuppliesBothInboxesWhenBothServicesAreEnabled(): void
    {
        $dispatcher = $this->dispatcherFor(faxEnabled: true, smsEnabled: true);

        $event = $dispatcher->dispatch(new ServiceInboxEvent(), ServiceInboxEvent::EVENT_NAME);

        self::assertSame(self::MODULE_URL . '/messageUI.php?type=fax', $event->getFaxInboxUrl());
        self::assertSame(self::MODULE_URL . '/messageUI.php?type=sms', $event->getSmsInboxUrl());
    }

    public function testSuppliesTheFaxViewerWithTheTokenViewFaxChecks(): void
    {
        $session = $this->session();
        $dispatcher = new EventDispatcher();
        BootstrapService::subscribeMessagingLinks($dispatcher, self::MODULE_URL, true, false, $session);

        $event = $dispatcher->dispatch(new FaxAttachmentViewEvent(), FaxAttachmentViewEvent::EVENT_NAME);

        self::assertSame(self::MODULE_URL . '/viewFax?type=fax', $event->getViewerUrl());
        $fields = $event->getViewerFields();
        self::assertSame('fax', $fields['type'] ?? null);
        self::assertTrue(CsrfUtils::verifyCsrfToken($fields['csrf_token_form'] ?? '', $session, 'contact-form'));
    }

    public function testSuppliesNoFaxViewerWhenFaxIsDisabled(): void
    {
        $dispatcher = $this->dispatcherFor(faxEnabled: false, smsEnabled: true);

        self::assertFalse($dispatcher->hasListeners(FaxAttachmentViewEvent::EVENT_NAME));
        $event = $dispatcher->dispatch(new FaxAttachmentViewEvent(), FaxAttachmentViewEvent::EVENT_NAME);
        self::assertNull($event->getViewerUrl());
    }

    private function dispatcherFor(bool $faxEnabled, bool $smsEnabled): EventDispatcher
    {
        $dispatcher = new EventDispatcher();
        BootstrapService::subscribeMessagingLinks($dispatcher, self::MODULE_URL, $faxEnabled, $smsEnabled, $this->session());
        return $dispatcher;
    }

    private function session(): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('csrf_private_key', 'test-private-key');
        return $session;
    }
}
