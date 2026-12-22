<?php

/**
 * The Daily Schedule window: one provider's appointments on one date, in the order the day
 * runs, opened in its own tab from the calendar's day view. View only.
 *
 * Needs patients/appt, as the calendar does. Dates of birth, addresses, phones, social security
 * numbers and insurance show only to a user who may also read demographics (patients/demo). A
 * user who may write appointments changes a category or status in place; the change is saved
 * by the calendar's own change endpoint (RescheduleEndpoint), which checks that access again.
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
use OpenEMR\Appointment\Schedule\ScheduleQuery;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final readonly class DailyScheduleController
{
    public const TEMPLATE = 'calendar/schedule/daily.html.twig';

    /** Administration > Config > UI/UX Enhancements > Schedule Windows: off by default. */
    public const SWITCH_GLOBAL = 'gbl_schedule_windows';

    public function __construct(
        private ScheduleLoader $loader,
        private Environment $twig,
        private bool $enabled,
        private bool $mayReadAppointments,
        private bool $mayReadDemographics,
        private bool $mayChangeAppointments,
        private bool $twelveHourTime,
        private string $csrfToken,
    ) {
    }

    public function show(Request $request): Response
    {
        if (!$this->enabled) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        if (!$this->mayReadAppointments) {
            return AccessDeniedHelper::createDeniedResponse('ACL check failed for patients/appt: Daily Schedule', xl('Daily Schedule'));
        }

        $query = ScheduleQuery::fromQuery($request->query);
        if ($query === null) {
            return new Response('', Response::HTTP_BAD_REQUEST);
        }
        $providers = $this->loader->providers([$query->providerId]);
        if ($providers === []) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $schedule = $this->loader->load($query->date, $query->date, $providers, $this->mayReadDemographics);
        return new Response(
            $this->twig->render(self::TEMPLATE, [
                'schedule' => $schedule->toArray($this->twelveHourTime),
                'mayEdit' => $this->mayChangeAppointments,
                // For the change endpoint when the page has no tab shell above it to take it from.
                'csrfToken' => $this->csrfToken,
            ]),
            Response::HTTP_OK,
            [
                'Content-Type' => 'text/html; charset=utf-8',
                // Names, SSNs and insurance numbers: keep the page out of browser and proxy caches.
                'Cache-Control' => 'no-store',
            ]
        );
    }
}
