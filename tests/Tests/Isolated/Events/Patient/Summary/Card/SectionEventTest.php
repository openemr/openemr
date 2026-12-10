<?php

/**
 * Isolated tests for SectionEvent card ordering
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events\Patient\Summary\Card;

use DomainException;
use OpenEMR\Events\Patient\Summary\Card\CardInterface;
use OpenEMR\Events\Patient\Summary\Card\SectionEvent;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class SectionEventTest extends TestCase
{
    public function testGetSectionReturnsConstructorValue(): void
    {
        $this->assertSame('secondary', (new SectionEvent('secondary'))->getSection());
    }

    public function testAddCardAppendsWhenPositionIsNull(): void
    {
        $event = new SectionEvent('secondary');
        $event->addCard($this->card('a'));
        $event->addCard($this->card('b'));
        $event->addCard($this->card('c'), null);

        $this->assertSame(['a', 'b', 'c'], $this->identifiers($event));
    }

    public function testAddCardPrependsAtPositionZero(): void
    {
        $event = new SectionEvent('secondary');
        $event->addCard($this->card('a'));
        $event->addCard($this->card('b'));
        $event->addCard($this->card('first'), 0);

        $this->assertSame(['first', 'a', 'b'], $this->identifiers($event));
    }

    public function testAddCardInsertsAtPositionOne(): void
    {
        $event = new SectionEvent('secondary');
        $event->addCard($this->card('a'));
        $event->addCard($this->card('b'));
        $event->addCard($this->card('middle'), 1);

        $this->assertSame(['a', 'middle', 'b'], $this->identifiers($event));
    }

    public function testAddCardRejectsDuplicateIdentifier(): void
    {
        $event = new SectionEvent('secondary');
        $event->addCard($this->card('a'));

        $this->expectException(DomainException::class);
        $event->addCard($this->card('a'), 0);
    }

    private function card(string $identifier): CardInterface
    {
        $card = $this->createStub(CardInterface::class);
        $card->method('getIdentifier')->willReturn($identifier);
        return $card;
    }

    /**
     * @return list<string>
     */
    private function identifiers(SectionEvent $event): array
    {
        return array_map(
            static fn(CardInterface $card): string => $card->getIdentifier(),
            $event->getCards()
        );
    }
}
