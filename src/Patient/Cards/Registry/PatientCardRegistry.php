<?php

/**
 * The cards page layouts can place, by id.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards\Registry;

final readonly class PatientCardRegistry
{
    /** @var array<string, PatientCard> */
    private array $cards;

    /**
     * @param list<PatientCard> $cards
     */
    public function __construct(array $cards)
    {
        $byId = [];
        foreach ($cards as $card) {
            $id = $card->id();
            if (array_key_exists($id, $byId)) {
                throw new \DomainException("Patient card id '$id' is registered twice");
            }
            $byId[$id] = $card;
        }
        $this->cards = $byId;
    }

    public function get(string $id): ?PatientCard
    {
        return $this->cards[$id] ?? null;
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return array_keys($this->cards);
    }
}
