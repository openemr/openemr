<?php

/**
 * FlowBoardDetailChange
 *
 * Changes an appointment's visit type or provider from the Flow Board. A new visit type also
 * becomes the appointment's title, as in the appointment dialog, since the board shows the
 * title; the appointment keeps its time and length. A Visit List patient belongs to its
 * provider's list, so its provider is changed in the appointment dialog instead.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\FlowBoard;

final readonly class FlowBoardDetailChange
{
    public function __construct(
        private FlowBoardStore $store,
    ) {
    }

    /**
     * @param ?int $categoryId the new visit type, or null to keep it
     * @param ?int $providerId the new provider, or null to keep it
     */
    public function apply(int $eventId, ?int $categoryId, ?int $providerId): FlowBoardChangeResult
    {
        $appointment = $this->store->appointment($eventId);
        if ($appointment === null) {
            return FlowBoardChangeResult::NotFound;
        }
        if ($appointment->repeating) {
            return FlowBoardChangeResult::Repeating;
        }

        // An unchanged value is kept even when it is no longer active.
        $categoryId ??= $appointment->categoryId;
        $title = null;
        if ($categoryId !== $appointment->categoryId) {
            $title = self::titleOf($this->store->categories(), $categoryId);
            if ($title === null) {
                return FlowBoardChangeResult::UnknownCategory;
            }
        }
        $providerId ??= $appointment->providerId;
        if ($providerId !== $appointment->providerId) {
            if ($appointment->visitList) {
                return FlowBoardChangeResult::VisitList;
            }
            if (self::titleOf($this->store->providers(), $providerId) === null) {
                return FlowBoardChangeResult::UnknownProvider;
            }
        }

        // The save is refused when the appointment was made repeating after it was read.
        $saved = $this->store->atomically(
            fn(): bool => $this->store->saveDetails($appointment, $categoryId, $title, $providerId)
        );
        return $saved ? FlowBoardChangeResult::Saved : FlowBoardChangeResult::Repeating;
    }

    /**
     * @param list<array{id: int, title: string}> $options
     */
    private static function titleOf(array $options, int $id): ?string
    {
        foreach ($options as $option) {
            if ($option['id'] === $id) {
                return $option['title'];
            }
        }
        return null;
    }
}
