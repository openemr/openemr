<?php

/**
 * Isolated tests for ESignFormRenderEvent (no listeners → empty HTML).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events\ESign;

use OpenEMR\Events\ESign\ESignFormRenderEvent;
use OpenEMR\Events\ESign\ESignFormRenderEventNotifier;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[Group('isolated')]
final class ESignFormRenderEventTest extends TestCase
{
    public function testNoListenersLeavesHtmlEmpty(): void
    {
        $dispatcher = new EventDispatcher();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $event = (new ESignFormRenderEventNotifier($dispatcher, $logger))->notify(
            'form',
            1,
            10,
            20,
        );

        $this->assertSame('', $event->getHtml());
        $this->assertSame('form', $event->getContext());
        $this->assertSame(1, $event->getUserId());
    }

    public function testListenerCanAppendHtml(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ESignFormRenderEvent::EVENT_NAME,
            static function (ESignFormRenderEvent $event): void {
                $event->appendHtml('<div id="openpgp-test"></div>');
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $event = (new ESignFormRenderEventNotifier($dispatcher, $logger))->notify('encounter', 2);
        $this->assertSame('<div id="openpgp-test"></div>', $event->getHtml());
    }
}
