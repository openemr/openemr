<?php

/**
 * Isolated tests for the events through which a module supplies messaging links
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events\Messaging;

use OpenEMR\Events\Messaging\FaxAttachmentViewEvent;
use OpenEMR\Events\Messaging\ServiceInboxEvent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class MessagingLinkEventsTest extends TestCase
{
    public function testServiceInboxEventHasNoInboxesWithoutAListener(): void
    {
        $event = (new EventDispatcher())->dispatch(new ServiceInboxEvent(), ServiceInboxEvent::EVENT_NAME);

        self::assertNull($event->getFaxInboxUrl());
        self::assertNull($event->getSmsInboxUrl());
    }

    public function testServiceInboxEventKeepsEachInboxSeparately(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ServiceInboxEvent::EVENT_NAME, static function (ServiceInboxEvent $event): void {
            $event->setSmsInboxUrl('/sms');
        });

        $event = $dispatcher->dispatch(new ServiceInboxEvent(), ServiceInboxEvent::EVENT_NAME);

        self::assertNull($event->getFaxInboxUrl());
        self::assertSame('/sms', $event->getSmsInboxUrl());

        $event->setFaxInboxUrl('/fax');
        self::assertSame('/fax', $event->getFaxInboxUrl());
    }

    public function testFaxAttachmentViewEventHasNoViewerWithoutAListener(): void
    {
        $event = (new EventDispatcher())->dispatch(new FaxAttachmentViewEvent(), FaxAttachmentViewEvent::EVENT_NAME);

        self::assertNull($event->getViewerUrl());
        self::assertSame([], $event->getViewerFields());
    }

    public function testFaxAttachmentViewEventCarriesTheListenersViewer(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(FaxAttachmentViewEvent::EVENT_NAME, static function (FaxAttachmentViewEvent $event): void {
            $event->setViewer('/view', ['token' => 'abc']);
        });

        $event = $dispatcher->dispatch(new FaxAttachmentViewEvent(), FaxAttachmentViewEvent::EVENT_NAME);

        self::assertSame('/view', $event->getViewerUrl());
        self::assertSame(['token' => 'abc'], $event->getViewerFields());
    }
}
