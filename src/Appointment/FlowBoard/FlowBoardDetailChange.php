<?php

/**
 * Changes an appointment's visit type or provider from the Flow Board. A new visit type also
 * becomes the appointment's title, as in the appointment dialog, since the board shows the
 * title; the appointment keeps its time and length. A Visit List patient belongs to its
 * provider's list, so its provider is changed in the appointment dialog. An appointment with
 * several providers is a set of copies, one per provider, that the dialog keeps alike, so its
 * visit type and provider are both changed there. After a save it
 * sends AppointmentSetEvent, as the appointment dialog does, so modules that act on appointment
 * changes (real-time eligibility, telehealth) see it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\FlowBoard;

use OpenEMR\Events\Appointments\AppointmentSetEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class FlowBoardDetailChange
{
    public function __construct(
        private FlowBoardStore $store,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * @param ?int $categoryId the new visit type, or null to keep it
     * @param ?int $providerId the new provider, or null to keep it
     */
    /**
     * @param ?string $shownDate the date (Y-m-d) the board showed the appointment on, or null
     *                           when the board didn't say; an appointment since moved to
     *                           another date is not changed
     */
    public function apply(int $eventId, ?int $categoryId, ?int $providerId, ?string $shownDate = null): FlowBoardChangeResult
    {
        $saved = $this->store->atomically(function () use ($eventId, $categoryId, $providerId, $shownDate): FlowBoardChangeResult|FlowBoardAppointment {
            // Read locked, so the checks below hold for the row that is written.
            $appointment = $this->store->appointment($eventId);
            if ($appointment === null) {
                return FlowBoardChangeResult::NotFound;
            }
            if ($appointment->repeating) {
                return FlowBoardChangeResult::Repeating;
            }
            if ($shownDate !== null && $appointment->date !== $shownDate) {
                return FlowBoardChangeResult::Changed;
            }

            // Only what changes is written. An unchanged value is kept even when no longer active.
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
                if (self::titleOf($this->store->providers(), $providerId) === null) {
                    return FlowBoardChangeResult::UnknownProvider;
                }
            }
            if ($categoryId === null && $providerId === null) {
                return FlowBoardChangeResult::Saved;
            }
            if ($appointment->providerGroup) {
                return FlowBoardChangeResult::ProviderGroup;
            }

            $this->store->saveDetails($appointment, $categoryId, $title, $providerId);
            return $appointment->withDetails($categoryId, $providerId);
        });
        if ($saved instanceof FlowBoardChangeResult) {
            return $saved;
        }

        // After the commit, so listeners read the saved appointment. Both naming conventions:
        // the dialog posts form_*, and listeners also read pc_* (as Comlink reads pc_catid).
        $event = new AppointmentSetEvent([
            'pc_eid' => $saved->eventId,
            'pc_pid' => $saved->patientId,
            'pc_catid' => $saved->categoryId,
            'pc_aid' => $saved->providerId,
            'form_pid' => $saved->patientId,
            'form_category' => $saved->categoryId,
            'form_provider' => $saved->providerId,
        ]);
        $event->setEventId($saved->eventId);
        $this->dispatcher->dispatch($event, AppointmentSetEvent::EVENT_HANDLE);
        return FlowBoardChangeResult::Saved;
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
