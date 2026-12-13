<?php

/**
 * Renders the patient dashboard Recall card after checking the appointment result and Recall Board setting.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards;

use Closure;
use OpenEMR\Common\Twig\TwigContainer;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\Summary\Card\RenderEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class RecallCardRenderer
{
    public function __construct(
        private OEGlobalsBag $globals,
        private EventDispatcherInterface $events,
        private TwigContainer $twig,
    ) {
    }

    /**
     * @param Closure(string): array{title: string, initiallyCollapsed: bool, recalls: list<array{date: mixed, reason: mixed}>} $loadCardData
     */
    public function render(bool $appointmentsAvailable, int $appointmentCount, Closure $loadCardData): string
    {
        if (!$appointmentsAvailable || $this->globals->getBoolean('disable_rcb')) {
            return '';
        }

        $id = 'recall_ps_expand';
        $data = $loadCardData($id);
        $event = $this->events->dispatch(new RenderEvent('recall'), RenderEvent::EVENT_HANDLE);
        return $this->twig->getTwig()->render('patient/card/recall.html.twig', [
            'id' => $id,
            'recallsAvailable' => $appointmentCount > 0 || $data['recalls'] !== [],
            'prependedInjection' => $event->getPrependedInjection(),
            'appendedInjection' => $event->getAppendedInjection(),
        ] + $data);
    }
}
