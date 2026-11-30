<?php

/**
 * The cards in one card section: what SectionEvent listeners add, then the page's own
 * cards, less those the user's ACL doesn't allow.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Controllers\Interface\PatientFile\Summary;

use OpenEMR\Events\Patient\Summary\Card\CardInterface;
use OpenEMR\Events\Patient\Summary\Card\SectionEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final readonly class SectionCards
{
    /**
     * @param \Closure(string, string): bool $aclCheck section and value of an ACL check
     */
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private \Closure $aclCheck,
    ) {
    }

    /**
     * @param list<CardInterface> $pageCards the page's own cards, after the listeners' cards
     * @return list<CardView>
     */
    public function views(string $section, array $pageCards = []): array
    {
        $event = $this->dispatcher->dispatch(new SectionEvent($section), SectionEvent::EVENT_HANDLE);
        foreach ($pageCards as $card) {
            $event->addCard($card);
        }

        $views = [];
        foreach ($event->getCards() as $card) {
            if ($card instanceof CardInterface && $this->allowed($card->getAcl())) {
                $views[] = CardView::fromSectionCard($card);
            }
        }

        return $views;
    }

    /**
     * @param array<mixed> $acl [section, value], or empty for no check
     */
    private function allowed(array $acl): bool
    {
        if ($acl === []) {
            return true;
        }
        $section = $acl[0] ?? null;
        $value = $acl[1] ?? null;

        return is_string($section) && is_string($value) && ($this->aclCheck)($section, $value);
    }
}
