<?php

/**
 * Isolated tests for SectionCards, which collects the cards in one card section.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Controllers\Interface\PatientFile\Summary;

use OpenEMR\Controllers\Interface\PatientFile\Summary\SectionCards;
use OpenEMR\Events\Patient\Summary\Card\CardModel;
use OpenEMR\Events\Patient\Summary\Card\SectionEvent;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[Group('isolated')]
class SectionCardsTest extends TestCase
{
    #[Test]
    public function listenerCardsComeBeforeThePageCards(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(SectionEvent::EVENT_HANDLE, function (SectionEvent $event) use ($dispatcher): void {
            if ($event->getSection() === SectionEvent::DEMOGRAPHICS) {
                $event->addCard($this->card($dispatcher, 'module_card'));
            }
        });

        $views = (new SectionCards($dispatcher, static fn(string $section, string $value): bool => true))
            ->views(SectionEvent::DEMOGRAPHICS, [$this->card($dispatcher, 'demographics')]);

        self::assertSame(['module_card', 'demographics'], array_map(static fn($view): mixed => $view->vars['id'], $views));
    }

    #[Test]
    public function cardsTheAclRefusesAreLeftOut(): void
    {
        $dispatcher = new EventDispatcher();
        $acl = static fn(string $section, string $value): bool => $value !== 'secret';

        $views = (new SectionCards($dispatcher, $acl))->views(SectionEvent::NOTES, [
            $this->card($dispatcher, 'open'),
            $this->card($dispatcher, 'hidden', ['patients', 'secret']),
            $this->card($dispatcher, 'allowed', ['patients', 'notes']),
        ]);

        self::assertSame(['open', 'allowed'], array_map(static fn($view): mixed => $view->vars['id'], $views));
    }

    #[Test]
    public function aSectionNobodyListensToHasOnlyThePageCards(): void
    {
        $dispatcher = new EventDispatcher();

        self::assertSame([], (new SectionCards($dispatcher, static fn(string $section, string $value): bool => true))->views(SectionEvent::PRIMARY));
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
