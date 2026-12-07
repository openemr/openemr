<?php

/**
 * Section Event
 *
 * Event that can be used to render a block of Cards.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Robert Down <robertdown@live.com>
 * @copyright Copyright (c) 2022 Robert Down <robertdown@live.com
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\Patient\Summary\Card;

use DomainException;
use Symfony\Contracts\EventDispatcher\Event;

class SectionEvent extends Event
{
    /**
     * The checkViewAuth event occurs when a user attempts to view a
     * patient record from the demographics screen
     */
    const EVENT_HANDLE = 'section.render';

    /**
     * @var list<CardInterface>
     */
    private array $cards;

    /**
     * @param string $section The section being rendered
     */
    public function __construct(
        private readonly string $section
    ) {
        $this->cards = [];
    }

    /**
     * Return the section name being rendered
     *
     * @return string
     */
    public function getSection(): string
    {
        return $this->section;
    }

    /**
     * Return an array of CardInterface objects
     *
     * @return list<CardInterface>
     */
    public function getCards(): array
    {
        return $this->cards;
    }

    /**
     * Add a new Card to the Card Array.
     *
     * @param CardInterface $card
     * @param ?int $position Define a specific position in array. Null to append, 0 to prepend
     * @return void
     */
    public function addCard(CardInterface $card, ?int $position = null): void
    {
        $currentCards = $this->getCardIdentifiers();
        if (in_array($card->getIdentifier(), $currentCards, true)) {
            throw new DomainException("Card {$card->getIdentifier()} is not unique in current list");
        }

        if ($position === null) {
            $this->cards[] = $card;
        } else {
            array_splice($this->cards, $position, 0, [$card]);
        }
    }

    /**
     * Private function returning an array of card identifiers
     *
     * @return list<string>
     */
    private function getCardIdentifiers(): array
    {
        return array_map(
            static fn(CardInterface $card): string => $card->getIdentifier(),
            $this->cards
        );
    }
}
