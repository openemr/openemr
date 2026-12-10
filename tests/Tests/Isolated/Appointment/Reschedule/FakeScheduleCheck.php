<?php

/**
 * FakeScheduleCheck
 *
 * A schedule check that gives one warning (or none) and records what it was asked.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Reschedule;

use DateTimeImmutable;
use DateTimeZone;
use Lcobucci\Clock\FrozenClock;
use OpenEMR\Appointment\Reschedule\AppointmentChange;
use OpenEMR\Appointment\Reschedule\AppointmentMove;
use OpenEMR\Appointment\Reschedule\AppointmentReschedule;
use OpenEMR\Appointment\Reschedule\AppointmentSetNotice;
use OpenEMR\Appointment\Reschedule\RescheduleAppointment;
use OpenEMR\Appointment\Reschedule\ScheduleCheck;
use OpenEMR\Appointment\Reschedule\ScheduleWarning;
use OpenEMR\Events\Appointments\AppointmentSetEvent;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class FakeScheduleCheck implements ScheduleCheck
{
    /** Today for the services (Y-m-d): before the dates the tests move from, unless one says. */
    public const TODAY = '2026-01-01';

    /** @var list<string> each question as "date time provider" */
    public array $asked = [];

    public function __construct(private readonly ?ScheduleWarning $warning = null)
    {
    }

    public function warning(RescheduleAppointment $appointment, DateTimeImmutable $date, string $startTime, int $providerId): ?ScheduleWarning
    {
        $this->asked[] = $date->format('Y-m-d') . ' ' . $startTime . ' ' . $providerId;
        return $this->warning;
    }

    /**
     * The services as the endpoint builds them, with this check and a dispatcher whose
     * appointment.set events are collected in $announced, on the given day.
     *
     * @param list<AppointmentSetEvent> $announced
     * @return array{AppointmentReschedule, AppointmentChange, AppointmentMove}
     */
    public function services(FakeRescheduleStore $store, array &$announced = [], string $today = self::TODAY): array
    {
        $events = new EventDispatcher();
        $events->addListener(AppointmentSetEvent::EVENT_HANDLE, static function (AppointmentSetEvent $event) use (&$announced): void {
            $announced[] = $event;
        });
        $notice = new AppointmentSetNotice($store, $events);
        $clock = new FrozenClock(new DateTimeImmutable($today . ' 12:00', new DateTimeZone(date_default_timezone_get())));
        return [
            new AppointmentReschedule($store, $this, $notice, $clock),
            new AppointmentChange($store, new FakeChangeChoices(), $this, $notice, $clock),
            new AppointmentMove($store, $this, $notice, new FakeChangeChoices(), $clock),
        ];
    }
}
