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

namespace OpenEMR\Events\Patient\Summary\Card;

use DomainException;
use Symfony\Contracts\EventDispatcher\Event;

class SectionEvent extends Event
{
    /**
     * The Dashboard's main column. Cards added here render at the top of the Dashboard.
     */
    public const PRIMARY = 'primary';

    /**
     * The Dashboard's right-hand column.
     */
    public const SECONDARY = 'secondary';

    /**
     * The main column of the patient's Demographics page, before the Demographics, Billing
     * and Insurance cards.
     */
    public const DEMOGRAPHICS = 'demographics';

    /**
     * The main column of the patient's Notes page, after the Messages card.
     */
    public const NOTES = 'notes';

    /**
     * The checkViewAuth event occurs when a user attempts to view a
     * patient record from the demographics screen
     */
    const EVENT_HANDLE = 'section.render';

    /**
     * @var array $cards Array of CardInterface objects
     */
    private $cards;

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
     * @return array
     */
    public function getCards(): array
    {
        return $this->cards;
    }

    /**
     * Add a new Card to the Card Array.
     *
     * @param CardInterface $card
     * @param null|int $position Define a specific position in array. Null to append, 0 to prepend
     * @return void
     */
    public function addCard(CardInterface $card, $position = null): void
    {
        $currentCards = $this->getCardIdentifiers();
        if (in_array($card->getIdentifier(), $currentCards)) {
            throw new DomainException("Card {$card->getIdentifier()} is not unique in current list");
        }

        // @todo ensure position is an integer or null
        // if (!is_int($position) || !is_null($position)) {
        //     throw new LogicException('Position parameter must be either null or an interger');
        // }
        if ($position == null || !is_int($position)) {
            $this->cards[] = $card;
        } else {
            array_splice($this->cards, $position, 0, [$card]);
        }
    }

    /**
     * Private function returning an array of card identifiers
     *
     * @return array
     */
    private function getCardIdentifiers(): array
    {
        $_idArr = [];

        if (count($this->cards) === 0) {
            return $_idArr;
        }

        foreach ($this->cards as $card) {
            if (!$card instanceof CardInterface) {
                $objtype = $card::class;
                throw new \UnexpectedValueException("Expecting an object implementing CardInterface. Received {$objtype}");
            }
            $_idArr[] = $card->getIdentifier();
        }
        return $_idArr;
    }
}
