<?php

/**
 * FlowBoardDetailChange
 *
 * Changes an appointment's visit type or provider from the Flow Board. A new visit type also
 * becomes the appointment's title, as in the appointment dialog, since the board shows the
 * title; the appointment keeps its time and length. A Visit List patient belongs to its
 * provider's list, and an appointment with several providers is a set of copies, one per
 * provider, so their providers are changed in the appointment dialog instead.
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

        // Only what changes is written, so a change made meanwhile to the other field (by
        // another user, say) is kept. An unchanged value is kept even when no longer active.
        if ($categoryId === $appointment->categoryId) {
            $categoryId = null;
        }
        if ($providerId === $appointment->providerId) {
            $providerId = null;
        }
        $title = null;
        if ($categoryId !== null) {
            $title = self::titleOf($this->store->categories(), $categoryId);
            if ($title === null) {
                return FlowBoardChangeResult::UnknownCategory;
            }
        }
        if ($providerId !== null) {
            if ($appointment->visitList) {
                return FlowBoardChangeResult::VisitList;
            }
            if ($appointment->providerGroup) {
                return FlowBoardChangeResult::ProviderGroup;
            }
            if (self::titleOf($this->store->providers(), $providerId) === null) {
                return FlowBoardChangeResult::UnknownProvider;
            }
        }
        if ($categoryId === null && $providerId === null) {
            return FlowBoardChangeResult::Saved;
        }

        // The store checks the locked row again: it may have been made repeating, or put on a
        // Visit List, since it was read.
        return $this->store->atomically(
            fn(): FlowBoardChangeResult => $this->store->saveDetails($appointment, $categoryId, $title, $providerId)
        );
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
