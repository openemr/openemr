<?php

/**
 * One card on a patient page: the Twig template that draws it and the variables it takes.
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
use OpenEMR\Events\Patient\Summary\Card\RenderEvent;
use OpenEMR\Services\Globals\UserSettingsService;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final readonly class CardView
{
    /**
     * @param array<string, mixed> $vars
     */
    public function __construct(
        public string $template,
        public array $vars,
    ) {
    }

    /**
     * A card from a SectionEvent, drawn the way the Dashboard's primary section draws it.
     */
    public static function fromSectionCard(CardInterface $card): self
    {
        $btnLabel = false;
        if ($card->canAdd()) {
            $btnLabel = 'Add';
        } elseif ($card->canEdit()) {
            $btnLabel = 'Edit';
        }

        return new self($card->getTemplateFile(), self::merged([
            'title' => $card->getTitle(),
            'id' => $card->getIdentifier(),
            'initiallyCollapsed' => $card->isInitiallyCollapsed(),
            'card_bg_color' => $card->getBackgroundColorClass(),
            'card_text_color' => $card->getTextColorClass(),
            'forceAlwaysOpen' => !$card->canCollapse(),
            'btnLabel' => $btnLabel,
            // Fallback only: a card with a button supplies its own btnLink.
            'btnLink' => '#',
        ], $card->getTemplateVariables()));
    }

    /**
     * Defaults overridden by a card's own template variables. Only string keys are template
     * variables, so any others are dropped.
     *
     * @param array<string, mixed> $defaults
     * @param array<mixed> $cardVariables
     * @return array<string, mixed>
     */
    public static function merged(array $defaults, array $cardVariables): array
    {
        foreach ($cardVariables as $name => $value) {
            if (is_string($name)) {
                $defaults[$name] = $value;
            }
        }

        return $defaults;
    }

    /**
     * Whether the user last left this card collapsed. A card the user has never toggled
     * starts collapsed, as on the Dashboard.
     */
    public static function initiallyCollapsed(string $cardId): bool
    {
        $setting = UserSettingsService::getUserSetting($cardId);

        return $setting === null || $setting === '0';
    }

    /**
     * What listeners add before and after a card, through the card RenderEvent.
     *
     * @return array{prependedInjection: array<mixed>, appendedInjection: array<mixed>}
     */
    public static function injections(EventDispatcherInterface $dispatcher, string $cardId): array
    {
        $result = $dispatcher->dispatch(new RenderEvent($cardId), RenderEvent::EVENT_HANDLE);

        return [
            'prependedInjection' => $result->getPrependedInjection(),
            'appendedInjection' => $result->getAppendedInjection(),
        ];
    }
}
