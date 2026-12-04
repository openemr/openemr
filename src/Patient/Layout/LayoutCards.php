<?php

/**
 * The cards a layout puts in one region of a page, for the patient in the context: registry
 * cards that show for this patient, and the cards modules add to the sections the region
 * names. A card id the registry doesn't know is skipped (and logged), so a site layout that
 * names a card a later version drops still works.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Layout;

use OpenEMR\Patient\Cards\Registry\CardView;
use OpenEMR\Patient\Cards\Registry\PatientCardContext;
use OpenEMR\Patient\Cards\Registry\PatientCardRegistry;
use OpenEMR\Patient\Cards\Registry\SectionCards;
use Psr\Log\LoggerInterface;

final readonly class LayoutCards
{
    public function __construct(
        private PatientCardRegistry $registry,
        private PatientCardContext $context,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The region's cards, in layout order.
     *
     * @return list<CardView>
     */
    public function views(LayoutPage $page, LayoutRegion $region): array
    {
        [$before, $after] = $this->aroundFixed($page, $region);

        return [...$before, ...$after];
    }

    /**
     * The region's cards before the Dashboard's fixed cards, and those after them. In a
     * region without "@fixed", every card is before.
     *
     * @return array{list<CardView>, list<CardView>}
     */
    public function aroundFixed(LayoutPage $page, LayoutRegion $region): array
    {
        $before = [];
        $after = [];
        $pastFixed = false;
        foreach ($page->entries($region) as $entry) {
            if ($entry->kind === LayoutEntryKind::Fixed) {
                $pastFixed = true;
                continue;
            }
            $views = $this->entryViews($entry);
            if ($pastFixed) {
                $after = [...$after, ...$views];
            } else {
                $before = [...$before, ...$views];
            }
        }

        return [$before, $after];
    }

    /**
     * @return list<CardView>
     */
    private function entryViews(LayoutEntry $entry): array
    {
        if ($entry->kind === LayoutEntryKind::Section) {
            return (new SectionCards($this->context->dispatcher, $this->context->aclCheck))->views($entry->name);
        }

        $card = $this->registry->get($entry->name);
        if ($card === null) {
            $this->logger->warning('Patient page layout names a card that is not registered', ['card' => $entry->name]);
            return [];
        }
        $view = $card->view($this->context);

        return $view === null ? [] : [$view];
    }
}
