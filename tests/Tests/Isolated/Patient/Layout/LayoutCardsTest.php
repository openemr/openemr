<?php

/**
 * Isolated tests for LayoutCards, which turns a region of a layout page into cards.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Patient\Layout;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\Summary\Card\CardModel;
use OpenEMR\Events\Patient\Summary\Card\SectionEvent;
use OpenEMR\Patient\Cards\Registry\CardView;
use OpenEMR\Patient\Cards\Registry\PatientCard;
use OpenEMR\Patient\Cards\Registry\PatientCardContext;
use OpenEMR\Patient\Cards\Registry\PatientCardRegistry;
use OpenEMR\Patient\Layout\LayoutCards;
use OpenEMR\Patient\Layout\LayoutPage;
use OpenEMR\Patient\Layout\LayoutRegion;
use OpenEMR\Patient\Layout\PageLayoutParser;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[Group('isolated')]
class LayoutCardsTest extends TestCase
{
    #[Test]
    public function cardsComeInLayoutOrderAroundTheFixedCards(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(SectionEvent::EVENT_HANDLE, static function (SectionEvent $event) use ($dispatcher): void {
            if ($event->getSection() === SectionEvent::PRIMARY) {
                $event->addCard(new CardModel([
                    'dispatcher' => $dispatcher,
                    'identifier' => 'module_card',
                    'templateFile' => 'module.html.twig',
                    'templateVariables' => [],
                ]));
            }
        });
        $page = self::dashboard(['main' => ['section:primary', 'shown', 'hidden', '@fixed', 'after'], 'side' => ['@fixed']]);

        [$before, $after] = self::cards($dispatcher)->aroundFixed($page, LayoutRegion::Main);

        self::assertSame(['module_card', 'shown'], self::ids($before));
        self::assertSame(['after'], self::ids($after));
    }

    #[Test]
    public function aRegionWithoutFixedCardsHasThemAllBefore(): void
    {
        $page = self::dashboard(['top' => ['shown', 'after'], 'main' => ['@fixed'], 'side' => ['@fixed']]);
        $cards = self::cards(new EventDispatcher());

        self::assertSame(['shown', 'after'], self::ids($cards->views($page, LayoutRegion::Top)));
        self::assertSame([[], []], $cards->aroundFixed($page, LayoutRegion::Side));
    }

    #[Test]
    public function aCardTheRegistryDoesNotKnowIsSkipped(): void
    {
        $page = self::dashboard(['main' => ['retired_card', 'shown', '@fixed'], 'side' => ['@fixed']]);

        self::assertSame(['shown'], self::ids(self::cards(new EventDispatcher())->views($page, LayoutRegion::Main)));
    }

    #[Test]
    public function theRegistryRefusesTwoCardsWithOneId(): void
    {
        $this->expectException(\DomainException::class);

        new PatientCardRegistry([self::card('shown'), self::card('shown')]);
    }

    #[Test]
    public function theRegistryListsItsIds(): void
    {
        $registry = new PatientCardRegistry([self::card('a'), self::card('b')]);

        self::assertSame(['a', 'b'], $registry->ids());
        self::assertNull($registry->get('c'));
    }

    /**
     * @param array<string, list<string>> $regions
     */
    private static function dashboard(array $regions): LayoutPage
    {
        return (new PageLayoutParser())->parse('test', (string) json_encode([
            'pages' => [['id' => 'dashboard'] + $regions],
        ]))->dashboard;
    }

    private static function cards(EventDispatcher $dispatcher): LayoutCards
    {
        return new LayoutCards(
            new PatientCardRegistry([self::card('shown'), self::card('hidden', false), self::card('after')]),
            new PatientCardContext(
                7,
                $dispatcher,
                new OEGlobalsBag([]),
                static fn(string $section, string $value, string $user = '', string|array $returnValue = ''): bool => true,
                [],
                static fn(string $id): bool => false,
            ),
            new NullLogger(),
        );
    }

    private static function card(string $id, bool $shows = true): PatientCard
    {
        return new class ($id, $shows) implements PatientCard {
            public function __construct(private readonly string $id, private readonly bool $shows)
            {
            }

            public function id(): string
            {
                return $this->id;
            }

            public function view(PatientCardContext $context): ?CardView
            {
                return $this->shows ? new CardView('card.html.twig', ['id' => $this->id, 'pid' => $context->pid]) : null;
            }
        };
    }

    /**
     * @param list<CardView> $views
     * @return list<mixed>
     */
    private static function ids(array $views): array
    {
        return array_map(static fn(CardView $view): mixed => $view->vars['id'], $views);
    }
}
