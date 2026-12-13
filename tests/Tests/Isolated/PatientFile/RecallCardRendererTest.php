<?php

/**
 * Tests when the patient dashboard shows or suppresses the Recall card.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PatientFile;

use OpenEMR\Common\Twig\TwigContainer;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\Summary\Card\RenderEvent;
use OpenEMR\Patient\Cards\RecallCardRenderer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;

#[Group('isolated')]
final class RecallCardRendererTest extends TestCase
{
    public function testDisabledBoardSkipsRecallCard(): void
    {
        $this->assertCardSkipped('1', true);
    }

    public function testMissingAppointmentResultSkipsRecallCard(): void
    {
        $this->assertCardSkipped('0', false);
    }

    private function assertCardSkipped(string $disabled, bool $appointmentsAvailable): void
    {
        $twig = $this->createMock(TwigContainer::class);
        $twig->expects(self::never())->method('getTwig');
        $events = new EventDispatcher();
        $events->addListener(RenderEvent::EVENT_HANDLE, static function (): never {
            self::fail('A hidden card must not dispatch a render event.');
        });
        $renderer = new RecallCardRenderer(new OEGlobalsBag(['disable_rcb' => $disabled]), $events, $twig);

        self::assertSame('', $renderer->render($appointmentsAvailable, 0, static function (): never {
            self::fail('A hidden card must not query recalls.');
        }));
    }

    public function testEnabledBoardRendersRecallAndDispatchesEvent(): void
    {
        $events = new EventDispatcher();
        $cards = [];
        $events->addListener(RenderEvent::EVENT_HANDLE, static function (RenderEvent $event) use (&$cards): void {
            $cards[] = $event->getCard();
        });
        $renderer = new RecallCardRenderer(new OEGlobalsBag(['disable_rcb' => '0']), $events, $this->twig());

        $html = $renderer->render(true, 0, static fn(): array => [
            'title' => 'Recall',
            'initiallyCollapsed' => false,
            'recalls' => [['reason' => 'Annual visit', 'date' => '2026-10-20']],
        ]);

        self::assertSame(['recall'], $cards);
        self::assertStringContainsString('id="recall_ps_expand"', $html);
        self::assertStringContainsString('Annual visit', $html);
    }

    public function testMissingSettingDefaultsToShowingEmptyCard(): void
    {
        $renderer = new RecallCardRenderer(new OEGlobalsBag(), new EventDispatcher(), $this->twig());

        $html = $renderer->render(true, 0, static fn(): array => [
            'title' => 'Recall',
            'initiallyCollapsed' => false,
            'recalls' => [],
        ]);

        self::assertStringContainsString('id="recall_ps_expand"', $html);
        self::assertStringContainsString('No Recalls', $html);
    }

    private function twig(): TwigContainer
    {
        $environment = new Environment(new FilesystemLoader(dirname(__DIR__, 4) . '/templates'));
        foreach (['attr', 'text', 'safe_href', 'xlt', 'shortDate'] as $filter) {
            $environment->addFilter(new TwigFilter($filter, static fn(string $value): string => $value));
        }
        $twig = $this->createStub(TwigContainer::class);
        $twig->method('getTwig')->willReturn($environment);
        return $twig;
    }
}
