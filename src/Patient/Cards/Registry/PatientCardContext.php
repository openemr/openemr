<?php

/**
 * What every registry card may need to decide whether it shows and to draw itself, for one
 * patient and one request.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards\Registry;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\Summary\Card\CardInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final readonly class PatientCardContext
{
    /**
     * @param \Closure(string, string, string=, string|list<string>=): bool $aclCheck
     *        AclMain::aclCheckCore: section, value, user ('' for the current one), return value(s)
     * @param list<string> $hiddenCards the cards the site hides (HiddenCards::forSite())
     * @param \Closure(string): bool $initiallyCollapsed whether the user left a card collapsed, by element id
     */
    public function __construct(
        public int $pid,
        public EventDispatcherInterface $dispatcher,
        public OEGlobalsBag $globals,
        public \Closure $aclCheck,
        public array $hiddenCards,
        public \Closure $initiallyCollapsed,
    ) {
    }

    /**
     * Whether the current user has this ACL, at an optional return value such as 'write'.
     *
     * @param string|list<string> $returnValue
     */
    public function allows(string $section, string $value, string|array $returnValue = ''): bool
    {
        return ($this->aclCheck)($section, $value, '', $returnValue);
    }

    /**
     * Whether the site hides this card (an id from the hide_dashboard_cards global).
     */
    public function hides(string $hiddenCardId): bool
    {
        return in_array($hiddenCardId, $this->hiddenCards, true);
    }

    /**
     * Whether the user left the card with this element id collapsed.
     */
    public function collapsed(string $elementId): bool
    {
        return ($this->initiallyCollapsed)($elementId);
    }

    /**
     * What listeners add before and after a card, through the card RenderEvent.
     *
     * @return array{prependedInjection: array<mixed>, appendedInjection: array<mixed>}
     */
    public function injections(string $renderEventId): array
    {
        return CardView::injections($this->dispatcher, $renderEventId);
    }

    /**
     * A SectionEvent-style card, drawn as its section draws it, or null when the user's ACL
     * doesn't allow it.
     */
    public function sectionCardView(CardInterface $card, string $section): ?CardView
    {
        return (new SectionCards($this->dispatcher, $this->aclCheck))->view($card, $section);
    }
}
