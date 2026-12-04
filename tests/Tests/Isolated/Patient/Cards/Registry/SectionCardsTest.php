<?php

/**
 * Isolated tests for SectionCards, the cards modules add to a SectionEvent section.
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
use OpenEMR\Events\Patient\Summary\Card\SectionEvent;
use OpenEMR\Patient\Cards\Registry\CardView;
use OpenEMR\Patient\Cards\Registry\SectionCards;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[Group('isolated')]
class SectionCardsTest extends TestCase
{
    #[Test]
    public function cardsTheAclRefusesAreLeftOut(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(SectionEvent::EVENT_HANDLE, function (SectionEvent $event) use ($dispatcher): void {
            if ($event->getSection() === 'my_section') {
                $event->addCard($this->card($dispatcher, 'open'));
                $event->addCard($this->card($dispatcher, 'hidden', ['patients', 'secret']));
                $event->addCard($this->card($dispatcher, 'allowed', ['patients', 'notes']));
            }
        });
        $acl = static fn(string $section, string $value): bool => $value !== 'secret';

        $views = (new SectionCards($dispatcher, $acl))->views('my_section');

        self::assertSame(['open', 'allowed'], array_map(static fn(CardView $view): mixed => $view->vars['id'], $views));
    }

    #[Test]
    public function aSectionNobodyListensToHasNoCards(): void
    {
        self::assertSame([], (new SectionCards(new EventDispatcher(), static fn(string $section, string $value): bool => true))->views(SectionEvent::PRIMARY));
    }

    #[Test]
    public function oneCardIsCheckedAndDrawnAsItsSectionDrawsIt(): void
    {
        $dispatcher = new EventDispatcher();
        $sections = new SectionCards($dispatcher, static fn(string $section, string $value): bool => $value === 'demo');

        self::assertSame('portal_expand', $sections->view($this->card($dispatcher, 'portal', ['patients', 'demo']), SectionEvent::SECONDARY)?->vars['id']);
        self::assertNull($sections->view($this->card($dispatcher, 'portal', ['patients', 'notes']), SectionEvent::SECONDARY));
        self::assertNull($sections->view($this->card($dispatcher, 'portal', ['patients']), SectionEvent::SECONDARY));
    }

    /**
     * @param list<string> $acl
     */
    private function card(EventDispatcher $dispatcher, string $id, array $acl = []): CardModel
    {
        return new CardModel([
            'dispatcher' => $dispatcher,
            'identifier' => $id,
            'acl' => $acl,
            'templateFile' => 'patient/card/card_base.html.twig',
            'templateVariables' => [],
        ]);
    }
}
