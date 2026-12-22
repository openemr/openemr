<?php

/**
 * The Total Schedule window: the appointments of a range of dates and of the providers chosen,
 * a heading per day and then per provider, each provider's day in the order it runs. Opened in
 * its own tab from the calendar's header with the calendar's dates and providers; its own form
 * picks others. Days a provider has no patients are left out.
 *
 * Needs patients/appt, as the calendar does. Dates of birth, addresses, phones, social security
 * numbers and insurance show only to a user who may also read demographics (patients/demo). A
 * user who may write appointments changes a category, status or comment in place, as on the
 * Daily Schedule; the change is saved by the calendar's own change endpoint, which checks that
 * access again.
 *
 * How many days one page shows is limited by the Calendar settings (Total Schedule: Default
 * Number of Days Shown, Maximum Number of Days Shown), and how many appointments by MAX_APPOINTMENTS.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Controllers\Interface\Calendar;

use OpenEMR\Appointment\Schedule\ScheduleLoader;
use OpenEMR\Appointment\Schedule\ScheduleRangePreset;
use OpenEMR\Appointment\Schedule\ScheduleRangeProblem;
use OpenEMR\Appointment\Schedule\ScheduleRangeQuery;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Http\InputString;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final readonly class TotalScheduleController
{
    public const TEMPLATE = 'calendar/schedule/total.html.twig';

    /** Administration > Config > Calendar: how many days the window opens with. */
    public const DEFAULT_DAYS_GLOBAL = 'total_schedule_default_days';

    /** Administration > Config > Calendar: the most days one page shows. */
    public const MAX_DAYS_GLOBAL = 'total_schedule_max_days';

    /** The settings' defaults, also used when a setting is blank or below one. */
    public const DEFAULT_DAYS = 7;
    public const MAX_DAYS = 31;

    /**
     * The most patient appointments one page shows; past it, the page asks for fewer days or
     * providers instead.
     */
    public const MAX_APPOINTMENTS = 2000;

    public function __construct(
        private ScheduleLoader $loader,
        private Environment $twig,
        private ClockInterface $clock,
        private bool $enabled,
        private bool $mayReadAppointments,
        private bool $mayReadDemographics,
        private bool $mayChangeAppointments,
        private bool $twelveHourTime,
        private int $defaultDays,
        private int $maxDays,
        private string $csrfToken,
    ) {
    }

    public function show(Request $request): Response
    {
        if (!$this->enabled) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        if (!$this->mayReadAppointments) {
            return AccessDeniedHelper::createDeniedResponse('ACL check failed for patients/appt: Total Schedule', xl('Total Schedule'));
        }

        $maxDays = $this->maxDays > 0 ? $this->maxDays : self::MAX_DAYS;
        $defaultDays = $this->defaultDays > 0 ? $this->defaultDays : self::DEFAULT_DAYS;
        $choices = $this->loader->calendarProviders();
        $today = $this->clock->now();
        $query = ScheduleRangeQuery::fromQuery($request->query, $today, $defaultDays, $maxDays);
        $form = [
            'from' => InputString::of($request->query, 'from') ?? '',
            'to' => InputString::of($request->query, 'to') ?? '',
            // Kept on a refused range, so correcting the dates doesn't turn a selection into All.
            'providers' => self::askedProviders($request->query->all()['provider'] ?? [], $choices),
            'choices' => $choices,
            'presets' => ScheduleRangePreset::choices($today, $maxDays),
            'maxDays' => $maxDays,
        ];
        if ($query instanceof ScheduleRangeProblem) {
            return $this->page($form, null, match ($query) {
                ScheduleRangeProblem::NotUnderstood => 'notUnderstood',
                ScheduleRangeProblem::EndsBeforeStart => 'endsBeforeStart',
                ScheduleRangeProblem::TooLong => 'tooLong',
            }, Response::HTTP_BAD_REQUEST);
        }

        $form['from'] = $query->from->format('Y-m-d');
        $form['to'] = $query->to->format('Y-m-d');
        // Providers the user may not see are left out, as unknown ones are.
        $providers = $query->providerIds === [] ? $choices : $this->loader->providers($query->providerIds);
        $form['providers'] = array_keys($providers);
        if ($providers === []) {
            return $this->page($form, null, 'noProviders', Response::HTTP_OK);
        }

        $schedule = $this->loader->load(
            $query->from,
            $query->to,
            $providers,
            $this->mayReadDemographics,
            withNextAppointments: false,
        )->withoutEmptyDays();
        if ($schedule->appointmentCount() > self::MAX_APPOINTMENTS) {
            return $this->page($form, null, 'tooMany', Response::HTTP_OK);
        }
        return $this->page($form, $schedule->toArray($this->twelveHourTime), null, Response::HTTP_OK);
    }

    /**
     * The providers asked for that the user may choose, in the order asked; none when none were
     * asked (All). Anything else asked is left out.
     *
     * @param array<int, string> $choices
     * @return list<int>
     */
    private static function askedProviders(mixed $asked, array $choices): array
    {
        $ids = [];
        foreach (is_array($asked) ? $asked : [$asked] as $value) {
            if (is_string($value) && ctype_digit($value) && isset($choices[(int) $value])) {
                $ids[(int) $value] = (int) $value;
            }
        }
        return array_values($ids);
    }

    /**
     * @param array{from: string, to: string, providers: list<int>, choices: array<int, string>, presets: list<array{value: string, from: string, to: string}>, maxDays: int} $form
     * @param array<string, mixed>|null $schedule
     */
    private function page(array $form, ?array $schedule, ?string $problem, int $status): Response
    {
        return new Response(
            $this->twig->render(self::TEMPLATE, [
                'form' => $form,
                'schedule' => $schedule,
                'problem' => $problem,
                'maxAppointments' => self::MAX_APPOINTMENTS,
                'mayEdit' => $this->mayChangeAppointments,
                // For the change endpoint when the page has no tab shell above it to take it from.
                'csrfToken' => $this->csrfToken,
            ]),
            $status,
            [
                'Content-Type' => 'text/html; charset=utf-8',
                // Names, SSNs and insurance numbers: keep the page out of browser and proxy caches.
                'Cache-Control' => 'no-store',
            ]
        );
    }
}
