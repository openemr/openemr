<?php

/**
 * Isolated tests for CardView, which turns a patient card into a template and its variables.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Cards\Registry;

use OpenEMR\Events\Patient\Summary\Card\CardModel;
use OpenEMR\Events\Patient\Summary\Card\RenderEvent;
use OpenEMR\Events\Patient\Summary\Card\RenderModel;
use OpenEMR\Events\Patient\Summary\Card\SectionEvent;
use OpenEMR\Patient\Cards\Registry\CardView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[Group('isolated')]
class CardViewTest extends TestCase
{
    /**
     * @return array<string, array{bool, bool, string|false}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function buttonProvider(): array
    {
        return [
            'add wins over edit' => [true, true, 'Add'],
            'edit only' => [false, true, 'Edit'],
            'neither' => [false, false, false],
        ];
    }

    #[Test]
    #[DataProvider('buttonProvider')]
    public function sectionCardButtonFollowsWhatTheCardAllows(bool $add, bool $edit, string|false $expected): void
    {
        $view = CardView::fromSectionCard($this->card(['add' => $add, 'edit' => $edit]), SectionEvent::PRIMARY);

        self::assertSame($expected, $view->vars['btnLabel']);
    }

    #[Test]
    public function sectionCardCarriesItsTemplateAndSettings(): void
    {
        $view = CardView::fromSectionCard($this->card([
            'title' => 'Billing',
            'identifier' => 'billing',
            'templateFile' => 'patient/card/billing.html.twig',
            'initiallyCollapsed' => true,
            'collapse' => false,
            'backgroundColorClass' => 'bg-light',
        ]), SectionEvent::PRIMARY);

        self::assertSame('patient/card/billing.html.twig', $view->template);
        self::assertSame('Billing', $view->vars['title']);
        self::assertSame('billing', $view->vars['id']);
        self::assertTrue($view->vars['initiallyCollapsed']);
        self::assertTrue($view->vars['forceAlwaysOpen']);
        self::assertSame('bg-light', $view->vars['card_bg_color']);
    }

    #[Test]
    public function aSecondarySectionCardKeepsItsExpandElementId(): void
    {
        $card = $this->card(['identifier' => 'patient_portal']);
        $view = CardView::fromSectionCard($card, SectionEvent::SECONDARY);

        self::assertSame('patient_portal_expand', $view->vars['id']);
        self::assertSame($card, $view->vars['card']);
        self::assertTrue($view->vars['auth']);
        self::assertSame('html', $view->vars['linkMethod']);
        self::assertArrayNotHasKey('card', CardView::fromSectionCard($card, SectionEvent::PRIMARY)->vars);
    }

    #[Test]
    public function cardVariablesWinOverTheDefaults(): void
    {
        $view = CardView::fromSectionCard($this->card([
            'templateVariables' => ['id' => 'demographics_ps_expand', 'btnLink' => 'demographics_full.php'],
        ]), SectionEvent::PRIMARY);

        self::assertSame('demographics_ps_expand', $view->vars['id']);
        self::assertSame('demographics_full.php', $view->vars['btnLink']);
    }

    #[Test]
    public function injectionsCollectWhatListenersAddToTheCard(): void
    {
        $dispatcher = new EventDispatcher();
        $before = new RenderModel('before.html.twig', []);
        $after = new RenderModel('after.html.twig', []);
        $dispatcher->addListener(RenderEvent::EVENT_HANDLE, static function (RenderEvent $event) use ($before, $after): void {
            if ($event->getCard() === 'note') {
                $event->addPrependedData($before);
                $event->addAppendedData($after);
            }
        });

        self::assertSame(
            ['prependedInjection' => [$before], 'appendedInjection' => [$after]],
            CardView::injections($dispatcher, 'note')
        );
        self::assertSame(
            ['prependedInjection' => [], 'appendedInjection' => []],
            CardView::injections($dispatcher, 'disclosure')
        );
    }

    /**
     * @param array<string, mixed> $opts
     */
    private function card(array $opts): CardModel
    {
        return new CardModel(array_merge([
            'dispatcher' => new EventDispatcher(),
            'templateFile' => 'patient/card/card_base.html.twig',
            'templateVariables' => [],
        ], $opts));
    }
}
