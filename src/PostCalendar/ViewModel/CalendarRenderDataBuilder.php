<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\PostCalendar\ViewModel;

use OpenEMR\Appointment\VisitList\VisitListSchedule;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\PostCalendar\LegacyInputNarrowing;

/**
 * Orchestration layer that turns the legacy consumer's raw inputs
 * (the existing `$A_EVENTS`, `$providers`, `$times`, etc. that
 * pnuserapi.php builds) into the render-data array each of the six
 * Twig calendar templates iterates.
 *
 * The CalendarViewModel methods are pure transformations on single
 * events / single dates. This class composes them — looping events
 * per provider, computing nav URLs, building the day-grid structure
 * per view, etc. — so the consumer's switch to CalendarRenderer
 * stays small (build the data, hand it to the renderer) and the
 * orchestration is unit-testable.
 *
 * One public method per view: buildMonthScreenRenderData,
 * buildDayScreenRenderData, buildWeekScreenRenderData, and the
 * three matching print variants. Each is called from pnuserapi.php
 * by viewtype dispatch.
 *
 * Every view shows Visit Lists the same way: VisitListDayColumn takes a list's patients out of
 * one provider's day, and attachVisitLists() gives the list to its block's event.
 *
 * @phpstan-import-type AppointmentStatus from VisitListDayColumn
 * @phpstan-import-type VisitListData from VisitListDayColumn
 */
final readonly class CalendarRenderDataBuilder
{
    public function __construct(
        public CalendarViewModel $viewModel,
    ) {
    }

    /**
     * Category type carried on the calendar event id.
     *
     * The edit dialog uses 0 for a patient visit and 1 for a provider
     * appointment. Database values arrive as ints. An empty value opens
     * the patient tab.
     */
    public static function categoryTypeToken(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_string($value) && preg_match('/^[0-9]+$/', $value) === 1) {
            return $value;
        }

        return '';
    }

    /**
     * Build the render-data array for `month_print/outlook_ajax_template.html.twig`.
     *
     * Inputs are the same shape pnuserapi.php already assembles for
     * the legacy template — minimal additional work in the consumer
     * to call this.
     *
     * @param  array<string, list<array<string, mixed>>> $aEvents     Date-keyed events array (the legacy $A_EVENTS).
     * @param  list<array<string, mixed>>                $providers   List of provider rows.
     * @param  string                                    $dateYmd     YYYYMMDD form of the current date.
     * @param  list<string>                              $shortDayNames Localized day-name labels indexed 0..6.
     * @param  int                                       $calendarApptStyle  $GLOBALS['calendar_appt_style'] passed in.
     * @param  ?VisitListSchedule                        $visitLists  the Visit Lists of the dates shown; null shows none
     *
     * @return array<string, mixed>
     */
    public function buildMonthPrintRenderData(
        array $aEvents,
        array $providers,
        string $dateYmd,
        array $shortDayNames,
        int $calendarApptStyle,
        ?VisitListSchedule $visitLists = null,
        bool $isTwelveHourFormat = false
    ): array {
        // Mini-calendars for the current month and the subsequent
        // month. Anchor = YYYY-MM-15 to guarantee mktime success
        // regardless of $dateYmd's day.
        $year = substr($dateYmd, 0, 4);
        $month = substr($dateYmd, 4, 2);
        $currentAnchor = "{$year}-{$month}-15";
        $currentMini = $this->viewModel->buildMiniCalendar($currentAnchor);

        // Subsequent month: increment month, wrap year if needed.
        $monthInt = (int) $month;
        $yearInt = (int) $year;
        $monthInt++;
        if ($monthInt > 12) {
            $monthInt = 1;
            $yearInt++;
        }
        $nextAnchor = sprintf('%04d-%02d-15', $yearInt, $monthInt);
        $nextMini = $this->viewModel->buildMiniCalendar($nextAnchor);

        // Day-of-week map. Templates use this to decide when to open
        // and close <tr> rows in the day grid.
        $dowOfDate = [];
        foreach (array_keys($aEvents) as $date) {
            $ts = strtotime($date);
            if ($ts !== false) {
                $dowOfDate[$date] = (int) date('w', $ts);
            }
        }

        // First 7 weekday names for the column header.
        $dayHeaderDates = array_slice(array_keys($aEvents), 0, 7);

        // Decorate each event in place with the fields the template
        // expects (evtClass, content, eventDateYmd). Skip catids 2
        // and 3 here so the template's iteration doesn't need to
        // filter — keeps the template smaller.
        $decoratedEvents = [];
        foreach ($aEvents as $date => $events) {
            $eventDateYmd = substr($date, 0, 4) . substr($date, 5, 2) . substr($date, 8, 2);
            $decoratedEvents[$date] = [];
            // One cell holds every provider's events (the template picks each provider's),
            // so take out the patients on each provider's Visit Lists in turn.
            $lists = [];
            foreach ($providers as $provider) {
                $visitListDay = VisitListDayColumn::build(
                    $this->viewModel,
                    $events,
                    $visitLists,
                    self::providerId($provider),
                    $date,
                    $eventDateYmd,
                    [],
                    $isTwelveHourFormat
                );
                $events = $visitListDay->gridEvents;
                $lists += $visitListDay->lists;
            }
            foreach ($events as $event) {
                $catidRaw = $event['catid'] ?? 0;
                $catid = is_int($catidRaw) || is_string($catidRaw) ? (int) $catidRaw : 0;
                if ($catid === 2 || $catid === 3) {
                    continue;
                }
                $evtClass = $this->viewModel->eventClassForCategory($catid);
                $overrideRaw = $event['eventViewClass'] ?? null;
                if (is_string($overrideRaw)) {
                    $evtClass = $overrideRaw;
                }
                $content = $this->viewModel->buildMonthPrintEventContent(
                    $event,
                    $date,
                    $calendarApptStyle
                );

                $decoratedEvents[$date][] = array_merge($event, [
                    'eventDate'    => $eventDateYmd,
                    'evtClass'     => $evtClass,
                    'content'      => $content,
                ]);
            }
            $decoratedEvents[$date] = self::attachVisitLists($decoratedEvents[$date], $lists);
        }

        // Date label "March 2026" — single combined string for the
        // page header span.
        $currentTs = strtotime($currentAnchor);
        $dateLabel = $currentTs !== false ? date('F Y', $currentTs) : '';

        return [
            'providers'           => $providers,
            'dowList'             => $this->viewModel->dayOfWeekList(),
            'A_SHORT_DAY_NAMES'   => $shortDayNames,
            'dateLabel'           => $dateLabel,
            'dayHeaderDates'      => $dayHeaderDates,
            'currentMonthMini'    => $currentMini,
            'nextMonthMini'       => $nextMini,
            'A_EVENTS'            => $decoratedEvents,
            'dowOfDate'           => $dowOfDate,
        ];
    }

    /**
     * Build the render-data array for `week_print/outlook_ajax_template.html.twig`.
     *
     * week_print's per-provider layout pairs day N with day N+4 across
     * up to 4 rows. The consumer-side work is mostly assembling the
     * dayPairs structure the template iterates plus the date-range
     * header label.
     *
     * @param  array<string, list<array<string, mixed>>> $aEvents       Date-keyed events array.
     * @param  list<array<string, mixed>>                $providers
     * @param  list<string>                              $shortDayNames
     * @param  ?VisitListSchedule                        $visitLists    the Visit Lists of the dates shown; null shows none
     *
     * @return array<string, mixed>
     */
    public function buildWeekPrintRenderData(
        array $aEvents,
        array $providers,
        string $dateYmd,
        array $shortDayNames,
        int $calendarApptStyle,
        string $tplImagePath,
        ?VisitListSchedule $visitLists = null,
        bool $isTwelveHourFormat = false
    ): array {
        $year = substr($dateYmd, 0, 4);
        $month = substr($dateYmd, 4, 2);
        $currentMini = $this->viewModel->buildMiniCalendar("{$year}-{$month}-15");

        $monthInt = (int) $month;
        $yearInt = (int) $year;
        $monthInt++;
        if ($monthInt > 12) {
            $monthInt = 1;
            $yearInt++;
        }
        $nextMini = $this->viewModel->buildMiniCalendar(sprintf('%04d-%02d-15', $yearInt, $monthInt));

        // First and last dates for the page header "Month DD - Month DD".
        $dates = array_keys($aEvents);
        $firstDate = $dates[0] ?? '';
        $lastDate = $dates[count($dates) - 1] ?? '';

        $firstTs = $firstDate !== '' ? strtotime($firstDate) : false;
        $lastTs = $lastDate !== '' ? strtotime($lastDate) : false;

        $dateRange = [
            'firstMonth' => $firstTs !== false ? date('F', $firstTs) : '',
            'firstDay'   => $firstTs !== false ? date('d', $firstTs) : '',
            'lastMonth'  => $lastTs !== false ? date('F', $lastTs) : '',
            'lastDay'    => $lastTs !== false ? date('d', $lastTs) : '',
        ];

        // Per provider, build dayPairs: list of {left, right} pairs where
        // right is the date 4 days after left. Up to 4 pairs (the legacy
        // breaks at iter 4).
        $providersGrid = [];
        foreach ($providers as $provider) {
            $providerId = self::providerId($provider);

            $dayPairs = [];
            $loopcount = 0;
            foreach ($aEvents as $date => $events) {
                if ($loopcount >= 4) {
                    break;
                }
                $loopcount++;

                $dateTs = strtotime($date);
                $datePlusFourTs = $dateTs !== false ? $dateTs + (4 * 86400) : false;
                $datePlusFour = $datePlusFourTs !== false ? date('Y-m-d', $datePlusFourTs) : '';

                $leftEvents = $this->decorateWeekPrintDay(
                    $events,
                    $date,
                    $providerId,
                    $calendarApptStyle,
                    $tplImagePath,
                    $visitLists,
                    $isTwelveHourFormat
                );
                $rightDayEvents = $aEvents[$datePlusFour] ?? [];
                $rightEvents = $this->decorateWeekPrintDay(
                    $rightDayEvents,
                    $datePlusFour,
                    $providerId,
                    $calendarApptStyle,
                    $tplImagePath,
                    $visitLists,
                    $isTwelveHourFormat
                );

                $left = [
                    'weekdayLabel' => $dateTs !== false ? date('D', $dateTs) : '',
                    'dateMD'       => $dateTs !== false ? date('m/d', $dateTs) : '',
                    'events'       => $leftEvents,
                ];
                $right = isset($aEvents[$datePlusFour]) && $datePlusFourTs !== false
                    ? [
                        'weekdayLabel' => date('D', $datePlusFourTs),
                        'dateMD'       => date('m/d', $datePlusFourTs),
                        'events'       => $rightEvents,
                    ]
                    : null;

                $dayPairs[] = ['left' => $left, 'right' => $right];
            }

            $providersGrid[] = [
                'id'       => $providerId,
                'fname'    => is_string($provider['fname'] ?? null) ? $provider['fname'] : '',
                'lname'    => is_string($provider['lname'] ?? null) ? $provider['lname'] : '',
                'dayPairs' => $dayPairs,
            ];
        }

        return [
            'providers'         => $providersGrid,
            'dowList'           => $this->viewModel->dayOfWeekList(),
            'A_SHORT_DAY_NAMES' => $shortDayNames,
            'dateRange'         => $dateRange,
            'currentMonthMini'  => $currentMini,
            'nextMonthMini'     => $nextMini,
        ];
    }

    /**
     * Build the render-data array for `day_print/outlook_ajax_template.html.twig`.
     *
     * First timed view through the builder — brings the geometry +
     * overlap pipeline online. Per-event work runs:
     *   normalizeAllDayEvent -> extendInEventDuration (catid 2 only) ->
     *   computeEventGeometry -> overlap-positions lookup.
     *
     * @param  array<string, list<array<string, mixed>>> $aEvents
     * @param  list<array<string, mixed>>                $providers
     * @param  list<array{hour: int|string, minute: int|string, mer?: string}> $times
     * @param  list<string>                              $shortDayNames
     * @param  ?VisitListSchedule                        $visitLists  the day's Visit Lists; null shows none
     *
     * @return array<string, mixed>
     */
    public function buildDayPrintRenderData(
        array $aEvents,
        array $providers,
        array $times,
        int $intervalMinutes,
        string $dateYmd,
        array $shortDayNames,
        int $calendarApptStyle,
        string $tplImagePath,
        bool $isTwelveHourFormat,
        ?VisitListSchedule $visitLists = null
    ): array {
        $year = substr($dateYmd, 0, 4);
        $month = substr($dateYmd, 4, 2);
        $currentMini = $this->viewModel->buildMiniCalendar("{$year}-{$month}-15");

        $monthInt = (int) $month;
        $yearInt = (int) $year;
        $monthInt++;
        if ($monthInt > 12) {
            $monthInt = 1;
            $yearInt++;
        }
        $nextMini = $this->viewModel->buildMiniCalendar(sprintf('%04d-%02d-15', $yearInt, $monthInt));

        // Clinic window in minutes-from-midnight, derived from the
        // first and last entries of $times. Same derivation the legacy
        // does inline in every timed-view template.
        $firstTime = $times[0] ?? ['hour' => 0, 'minute' => 0];
        $lastTime = $times[count($times) - 1] ?? ['hour' => 0, 'minute' => 0];
        $clinicStartMin = ((int) $firstTime['hour']) * 60 + ((int) $firstTime['minute']);
        $clinicEndMin = ((int) $lastTime['hour']) * 60 + ((int) $lastTime['minute']);

        $timeslotHeightVal = 20;
        $timeslotHeightUnit = 'px';
        $timeslotCss = $timeslotHeightVal . $timeslotHeightUnit;

        // The displayed date is the only date in $aEvents for day_print
        // (the controller passes a single-day events list).
        $dates = array_keys($aEvents);
        $eventDate = $dates[0] ?? '';
        $eventTs = $eventDate !== '' ? strtotime($eventDate) : false;
        $dateHeader = [
            'dateLabel'     => $eventTs !== false ? date('d F Y', $eventTs) : '',
            'weekdayLabel'  => $eventTs !== false ? date('l', $eventTs) : '',
        ];
        $eventDateYmd = $eventDate !== ''
            ? substr($eventDate, 0, 4) . substr($eventDate, 5, 2) . substr($eventDate, 8, 2)
            : '';

        // timeRows for the times-column display. Each row carries the
        // displayLabel (already 12h-shifted via displayStartHour where
        // applicable) plus isOnTheHour for the boldface treatment.
        $timeRows = [];
        foreach ($times as $slot) {
            $hourInt = (int) $slot['hour'];
            $minuteInt = (int) $slot['minute'];
            $minuteStr = sprintf('%02d', $minuteInt);
            $displayHour = $this->viewModel->displayStartHour(sprintf('%02d:00:00', $hourInt), $isTwelveHourFormat);
            $startampm = ($slot['mer'] ?? '') === 'pm' ? 2 : 1;
            $timeRows[] = [
                'hour'         => $hourInt,
                'minute'       => $minuteInt,
                'startampm'    => $startampm,
                'isOnTheHour'  => $minuteInt === 0,
                'displayLabel' => $displayHour . ':' . $minuteStr,
            ];
        }

        // Per-provider decoration. Each provider gets a list of decorated
        // events with geometry, overlap-positions, and bodyContent.
        $providersGrid = [];
        $hasVisitList = false;
        foreach ($providers as $provider) {
            $providerId = self::providerId($provider);

            // Patients shown on a Visit List leave the timed grid; their blocks show the list.
            $visitListColumn = VisitListDayColumn::build(
                $this->viewModel,
                $aEvents[$eventDate] ?? [],
                $visitLists,
                $providerId,
                $eventDate,
                $eventDateYmd,
                [],
                $isTwelveHourFormat,
                0,
                $intervalMinutes
            );
            $rawDayEvents = $visitListColumn->gridEvents;

            $overlapPositions = $visitListColumn->overlapPositions(
                fn (array $events): array => $this->viewModel->detectEventOverlap($events, $times, $intervalMinutes, $providerId),
                $intervalMinutes
            );

            $decoratedEvents = $this->decorateDayPrintEvents(
                $rawDayEvents,
                $eventDateYmd,
                $eventDate,
                $providerId,
                $times,
                $intervalMinutes,
                $clinicStartMin,
                $clinicEndMin,
                $timeslotHeightVal,
                $timeslotHeightUnit,
                $overlapPositions,
                $calendarApptStyle,
                $tplImagePath,
                $isTwelveHourFormat
            );

            $providersGrid[] = [
                'id'       => $providerId,
                'fname'    => is_string($provider['fname'] ?? null) ? $provider['fname'] : '',
                'lname'    => is_string($provider['lname'] ?? null) ? $provider['lname'] : '',
                'username' => is_string($provider['username'] ?? null) ? $provider['username'] : '',
                'classForWeekend' => 'work-day', // print views don't legacy-distinguish; preserved as work-day
                'events'   => self::attachVisitLists($decoratedEvents, $visitListColumn->lists),
            ];
            $hasVisitList = $hasVisitList || $visitListColumn->lists !== [];
        }

        return [
            'providers'         => $providersGrid,
            'hasVisitList'      => $hasVisitList,
            'dowList'           => $this->viewModel->dayOfWeekList(),
            'A_SHORT_DAY_NAMES' => $shortDayNames,
            'dateHeader'        => $dateHeader,
            'currentMonthMini'  => $currentMini,
            'nextMonthMini'     => $nextMini,
            'timeRows'          => $timeRows,
            'timeslotCss'       => $timeslotCss,
        ];
    }

    /**
     * Decorate one day's events for one provider in day_print, including
     * geometry + overlap + IN-event lookahead.
     *
     * @param  list<array<string, mixed>> $events
     * @param  list<array{hour: int|string, minute: int|string}> $times
     * @param  array<int|string, array{width: float, leftpos: float}> $overlapPositions
     * @return list<array<string, mixed>>
     */
    private function decorateDayPrintEvents(
        array $events,
        string $eventDateYmd,
        string $eventDate,
        int $providerId,
        array $times,
        int $intervalMinutes,
        int $clinicStartMin,
        int $clinicEndMin,
        int $timeslotHeightVal,
        string $timeslotHeightUnit,
        array $overlapPositions,
        int $calendarApptStyle,
        string $tplImagePath,
        bool $isTwelveHourFormat
    ): array {
        $decorated = [];
        $firstTimeSlot = $times[0] ?? ['hour' => 0, 'minute' => 0];

        foreach ($events as $rawEvent) {
            $aidRaw = $rawEvent['aid'] ?? null;
            $aid = is_int($aidRaw) || is_string($aidRaw) ? (int) $aidRaw : 0;
            if ($aid !== 0 && $aid !== $providerId) {
                continue;
            }

            $eidRaw = $rawEvent['eid'] ?? null;
            if (!is_int($eidRaw) && !is_string($eidRaw)) {
                continue;
            }
            if ($eidRaw === '' || $eidRaw === 0) {
                continue;
            }

            // Per-event pipeline: all-day normalization -> IN duration
            // extension -> geometry -> overlap-positions.
            $event = $this->viewModel->normalizeAllDayEvent(
                $rawEvent,
                $firstTimeSlot,
                $clinicStartMin,
                $clinicEndMin
            );
            $event = $this->viewModel->extendInEventDuration(
                $event,
                $events,
                $providerId,
                $clinicEndMin
            );

            $startTime = is_string($event['startTime'] ?? null) ? $event['startTime'] : '00:00:00';
            $startMin = $this->viewModel->startTimeToMinutes($startTime);
            $durationSecRaw = $event['duration'] ?? 0;
            $durationSec = is_int($durationSecRaw) || is_string($durationSecRaw) ? (int) $durationSecRaw : 0;
            $durationMin = (int) ($durationSec / 60);

            $geometry = $this->viewModel->computeEventGeometry(
                $startMin,
                $durationMin,
                $clinicStartMin,
                $intervalMinutes,
                $timeslotHeightVal,
                $timeslotHeightUnit
            );

            $catidRaw = $event['catid'] ?? 0;
            $catid = is_int($catidRaw) || is_string($catidRaw) ? (int) $catidRaw : 0;
            $evtClass = $this->viewModel->eventClassForCategory($catid);
            $overrideRaw = $event['eventViewClass'] ?? null;
            if (is_string($overrideRaw)) {
                $evtClass = $overrideRaw;
            }

            $position = $overlapPositions[$eidRaw] ?? null;
            $divWidthCss = $position !== null ? 'width: ' . $position['width'] . '%' : '';
            $divLeftCss = $position !== null ? 'left: ' . $position['leftpos'] . '%' : '';

            $bodyContent = $this->viewModel->buildDayPrintEventContent(
                $event,
                $calendarApptStyle,
                $isTwelveHourFormat,
                $tplImagePath
            );

            $entry = [
                'eid'         => $eidRaw,
                'catid'       => $catid,
                'eventDate'   => $eventDateYmd,
                'evtClass'    => $evtClass,
                'catcolor'    => self::sanitizeCssColor(is_string($event['catcolor'] ?? null) ? $event['catcolor'] : ''),
                'evtTop'      => $geometry['top'],
                'evtHeight'   => $geometry['height'],
                'divWidth'    => $divWidthCss,
                'divLeft'     => $divLeftCss,
                'bodyContent' => $bodyContent,
            ];

            // IN events (catid 2) need the time-label DIV above the
            // body. The label sits one timeslot above the body.
            if ($catid === 2) {
                $inLabelTopPx = ($geometry['startInterval'] - 1) * $timeslotHeightVal;
                $entry['inLabelTop']     = $inLabelTopPx . $timeslotHeightUnit;
                $entry['inLabelHeight']  = $timeslotHeightVal . $timeslotHeightUnit;
                $startH = (int) substr($startTime, 0, 2);
                $startM = substr($startTime, 3, 2);
                $dispStartH = $this->viewModel->displayStartHour($startTime, $isTwelveHourFormat);
                $entry['inLabelContent'] = htmlspecialchars($dispStartH . ':' . $startM, ENT_QUOTES) . ' ' . $bodyContent;
            }

            $decorated[] = $entry;
        }

        return $decorated;
    }

    /**
     * Build the render-data array for `month/ajax_template.html.twig`.
     *
     * Screen view — adds the provider-picker + date-nav scaffolding
     * the print views don't carry, plus the per-event facility-row
     * lookup that drives the 3-way display dispatch
     * (normal / current-facility / filtered-other).
     *
     * The consumer is responsible for the monthSelectorHtml string
     * (ob_start the legacy require) and the chevron icon classes
     * (computed from session language_direction).
     *
     * @param  array<string, list<array<string, mixed>>> $aEvents
     * @param  list<array<string, mixed>>                $providers   Providers selected to be rendered (subset of provinfo).
     * @param  list<array<string, mixed>>                $provinfo    All providers (for the picker dropdown).
     * @param  list<array<string, mixed>>                $facilities
     * @param  list<string>                              $shortDayNames
     * @param  ?VisitListSchedule                        $visitLists  the Visit Lists of the dates shown; null shows none
     * @param  array<string, AppointmentStatus>          $appointmentStatuses apptstat titles and colors by option_id
     *
     * @return array<string, mixed>
     */
    public function buildMonthScreenRenderData(
        array $aEvents,
        array $providers,
        array $provinfo,
        array $facilities,
        string $dateYmd,
        array $shortDayNames,
        int $pcFacility,
        int $calendarApptStyle,
        string $tplImagePath,
        string $webroot,
        string $prevMonthUrl,
        string $nextMonthUrl,
        string $chevronIconLeft,
        string $chevronIconRight,
        string $monthSelectorHtml,
        bool $showAllFacilitiesOption,
        string $currentMonthLabel,
        ?VisitListSchedule $visitLists = null,
        array $appointmentStatuses = [],
        bool $isTwelveHourFormat = false
    ): array {
        $year = substr($dateYmd, 0, 4);
        $month = substr($dateYmd, 4, 2);
        $hoverCards = new CalendarHoverCard($appointmentStatuses, $isTwelveHourFormat);
        $currentMini = $this->viewModel->buildMiniCalendar(
            "{$year}-{$month}-15",
            $dateYmd
        );

        $isToday = $dateYmd === date('Ymd');

        // Selected provider usernames for the multi-select default.
        $selectedUsernames = [];
        foreach ($providers as $provider) {
            $uname = $provider['username'] ?? null;
            if (is_string($uname)) {
                $selectedUsernames[] = $uname;
            }
        }

        // Prev/next month YYYYMMDD with "stay on same day if possible"
        // (legacy block computes this with checkdate decrement).
        $cDay = (int) substr($dateYmd, 6, 2);
        $cMonth = (int) $month;
        $cYear = (int) $year;
        $prevMonthYmd = $this->computeAdjacentMonth($cYear, $cMonth, $cDay, -1);
        $nextMonthYmd = $this->computeAdjacentMonth($cYear, $cMonth, $cDay, 1);
        $prevMonthTs = strtotime($prevMonthYmd);
        $nextMonthTs = strtotime($nextMonthYmd);
        $prevMonthName = $prevMonthTs !== false ? date('F', $prevMonthTs) : '';
        $nextMonthName = $nextMonthTs !== false ? date('F', $nextMonthTs) : '';

        // Per-provider day grid. Each provider gets a table; each table
        // has a list of day cells. Pre-computed isStartOfWeek /
        // isEndOfWeek flags so the template knows when to open/close
        // <tr> tags without re-doing date math.
        $dowList = $this->viewModel->dayOfWeekList();
        $providersGrid = [];
        foreach ($providers as $provider) {
            $providerId = self::providerId($provider);

            $days = [];
            foreach ($aEvents as $date => $dateEvents) {
                $dateTs = strtotime($date);
                if ($dateTs === false) {
                    continue;
                }
                $dayOfWeek = (int) date('w', $dateTs);
                $eventDateYmd = substr($date, 0, 4) . substr($date, 5, 2) . substr($date, 8, 2);

                $isWeekend = $dayOfWeek === 0 || $dayOfWeek === 6;
                // Patients shown on a Visit List leave the cell's events; their blocks show the list.
                $visitListDay = VisitListDayColumn::build(
                    $this->viewModel,
                    $dateEvents,
                    $visitLists,
                    $providerId,
                    $date,
                    $eventDateYmd,
                    $appointmentStatuses,
                    $isTwelveHourFormat,
                    $pcFacility
                );
                $decoratedEvents = $this->decorateMonthScreenEvents(
                    $visitListDay->gridEvents,
                    $date,
                    $eventDateYmd,
                    $providerId,
                    $pcFacility,
                    $calendarApptStyle,
                    $tplImagePath,
                    $webroot
                );

                $days[] = [
                    'dateYmd'         => $eventDateYmd,
                    'dateDisplay'     => date('d', $dateTs),
                    'dateAttrTitle'   => date('d M Y', $dateTs),
                    'gotoUrl'         => $webroot . '/interface/main/calendar/index.php?' . QueryString::build([
                        'module' => 'PostCalendar',
                        'func' => 'view',
                        'viewtype' => 'day',
                        'Date' => $eventDateYmd,
                        'pc_username' => '',
                        'pc_category' => '',
                        'pc_topic' => '',
                    ]),
                    'classForWeekend' => $isWeekend ? 'weekend-day' : 'work-day',
                    'isStartOfWeek'   => $dayOfWeek === $dowList[0],
                    'isEndOfWeek'     => $dayOfWeek === $dowList[6],
                    'isHolidayDay'    => $this->dayHasHolidayOrClosed($dateEvents),
                    'events'          => self::attachHoverCards(
                        self::attachVisitLists($decoratedEvents, $visitListDay->lists),
                        $visitListDay->gridEvents,
                        $hoverCards,
                        (string) $date
                    ),
                ];
            }

            $dateHeaderLabels = [];
            foreach (array_slice(array_keys($aEvents), 0, 7) as $headerDate) {
                $hTs = strtotime($headerDate);
                $dateHeaderLabels[] = $hTs !== false ? date('D', $hTs) : '';
            }

            $providersGrid[] = [
                'id'                => $providerId,
                'fname'             => is_string($provider['fname'] ?? null) ? $provider['fname'] : '',
                'lname'             => is_string($provider['lname'] ?? null) ? $provider['lname'] : '',
                'dateHeaderLabels'  => $dateHeaderLabels,
                'days'              => $days,
            ];
        }

        $selectableFacilities = self::selectableFacilities($facilities, $pcFacility);

        return [
            'viewtype'                => 'month',
            'Date'                    => $dateYmd,
            'currentMonthLabel'       => $currentMonthLabel,
            'isToday'                 => $isToday,
            'PREV_MONTH_URL'          => $prevMonthUrl,
            'NEXT_MONTH_URL'          => $nextMonthUrl,
            'chevron_icon_left'       => $chevronIconLeft,
            'chevron_icon_right'      => $chevronIconRight,
            'dowList'                 => $dowList,
            'A_SHORT_DAY_NAMES'       => $shortDayNames,
            'prevMonth'               => $prevMonthYmd,
            'nextMonth'               => $nextMonthYmd,
            'prevMonthName'           => $prevMonthName,
            'nextMonthName'           => $nextMonthName,
            'currentMiniCal'          => $currentMini,
            'monthSelectorHtml'       => $monthSelectorHtml,
            'showFacilitySelect'      => self::showFacilitySelect($selectableFacilities, $showAllFacilitiesOption),
            'showAllFacilitiesOption' => $showAllFacilitiesOption,
            'pc_facility'             => $pcFacility,
            'facilities'              => self::sanitizeFacilityColors($selectableFacilities),
            'provinfo'                => $provinfo,
            'selectedUsernames'       => $selectedUsernames,
            'providersGrid'           => $providersGrid,
            'webroot'                 => $webroot,
        ];
    }

    /**
     * Decorate one day's events for one provider in month-screen.
     * Skips catid 2/3 (rendered nowhere in month). Looks up the
     * event's facility row, then computes the 3-way display dispatch
     * (matching pc_facility / not matching / no filter) — the
     * template just renders whichever variant the consumer chose.
     *
     * @param  list<array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    private function decorateMonthScreenEvents(
        array $events,
        string $eventDate,
        string $eventDateYmd,
        int $providerId,
        int $pcFacility,
        int $calendarApptStyle,
        string $tplImagePath,
        string $webroot
    ): array {
        $decorated = [];
        foreach ($events as $event) {
            $aidRaw = $event['aid'] ?? null;
            $aid = is_int($aidRaw) || is_string($aidRaw) ? (int) $aidRaw : 0;
            if ($aid !== 0 && $aid !== $providerId) {
                continue;
            }

            $catidRaw = $event['catid'] ?? 0;
            $catid = is_int($catidRaw) || is_string($catidRaw) ? (int) $catidRaw : 0;
            if ($catid === 2 || $catid === 3) {
                continue;
            }

            $eidRaw = $event['eid'] ?? null;
            if (!is_int($eidRaw) && !is_string($eidRaw)) {
                continue;
            }

            $evtClass = $this->viewModel->eventClassForCategory($catid);
            $overrideRaw = $event['eventViewClass'] ?? null;
            if (is_string($overrideRaw)) {
                $evtClass = $overrideRaw;
            }

            $catcolor = is_string($event['catcolor'] ?? null) ? $event['catcolor'] : '';
            $facilityRow = is_array($event['facility_row'] ?? null) ? $event['facility_row'] : null;
            $facilityId = is_array($facilityRow) && isset($facilityRow['id'])
                ? (is_int($facilityRow['id']) || is_string($facilityRow['id']) ? (int) $facilityRow['id'] : 0)
                : 0;

            // i18n decoration before content build — tooltip date prefix
            // via dateformat() (locale-aware day-name + month-name +
            // ordering) and patient_dob via oeFormatShortDate (respects
            // date_display_format). Legacy templates did this inline.
            $event = $this->addI18nDateDecoration($event, $eventDate);

            $built = $this->viewModel->buildMonthScreenEventContent(
                $event,
                $eventDate,
                $calendarApptStyle,
                $tplImagePath,
                $webroot
            );

            $display = $this->applyFacilityFilterDispatch(
                $pcFacility,
                $facilityId,
                $catcolor,
                $built['content'],
                $facilityRow
            );

            $pccattype = self::categoryTypeToken($event['pccattype'] ?? null);

            $decorated[] = [
                'eid'                 => $eidRaw,
                'eventDate'           => $eventDateYmd,
                'pccattype'           => $pccattype,
                'evtClass'            => $evtClass,
                'displayBgColor'      => $display['displayBgColor'],
                'displayContentHtml'  => $display['displayContentHtml'],
                'tooltip'             => $built['tooltip'],
            ];
        }

        return $decorated;
    }

    /**
     * Build the render-data array for `day/ajax_template.html.twig`.
     *
     * Combines month-screen's picker + nav scaffolding with day_print's
     * geometry pipeline. The big difference from day_print is the
     * screen-specific per-event decoration (groups, picture hover,
     * 3-way facility filter) handled by buildDayScreenEventContent.
     *
     * @param  array<string, list<array<string, mixed>>> $aEvents
     * @param  list<array<string, mixed>>                $providers
     * @param  list<array<string, mixed>>                $provinfo
     * @param  list<array<string, mixed>>                $facilities
     * @param  list<array{hour: int|string, minute: int|string, mer?: string}> $times
     * @param  list<string>                              $shortDayNames
     * @param  ?VisitListSchedule                        $visitLists  the day's Visit Lists; null shows none
     * @param  array<string, array{title: string, color: string}> $appointmentStatuses apptstat titles and colors by option_id
     *
     * @return array<string, mixed>
     */
    public function buildDayScreenRenderData(
        array $aEvents,
        array $providers,
        array $provinfo,
        array $facilities,
        array $times,
        int $intervalMinutes,
        string $dateYmd,
        array $shortDayNames,
        int $pcFacility,
        int $calendarApptStyle,
        string $tplImagePath,
        string $webroot,
        string $prevDayUrl,
        string $nextDayUrl,
        string $chevronIconLeft,
        string $chevronIconRight,
        string $monthSelectorHtml,
        bool $showAllFacilitiesOption,
        string $dayHeaderLabel,
        bool $isTwelveHourFormat,
        ?VisitListSchedule $visitLists = null,
        array $appointmentStatuses = []
    ): array {
        $year = substr($dateYmd, 0, 4);
        $month = substr($dateYmd, 4, 2);
        $hoverCards = new CalendarHoverCard($appointmentStatuses, $isTwelveHourFormat);
        $currentMini = $this->viewModel->buildMiniCalendar("{$year}-{$month}-15", $dateYmd);

        $isToday = $dateYmd === date('Ymd');

        $selectedUsernames = $this->extractSelectedUsernames($providers);

        $cDay = (int) substr($dateYmd, 6, 2);
        $cMonth = (int) $month;
        $cYear = (int) $year;
        $prevMonthYmd = $this->computeAdjacentMonth($cYear, $cMonth, $cDay, -1);
        $nextMonthYmd = $this->computeAdjacentMonth($cYear, $cMonth, $cDay, 1);
        $prevMonthName = $this->ymdMonthName($prevMonthYmd);
        $nextMonthName = $this->ymdMonthName($nextMonthYmd);

        $firstTime = $times[0] ?? ['hour' => 0, 'minute' => 0];
        $lastTime = $times[count($times) - 1] ?? ['hour' => 0, 'minute' => 0];
        $clinicStartMin = ((int) $firstTime['hour']) * 60 + ((int) $firstTime['minute']);
        $clinicEndMin = ((int) $lastTime['hour']) * 60 + ((int) $lastTime['minute']);

        $timeslotHeightVal = 20;
        $timeslotHeightUnit = 'px';
        $timeslotCss = $timeslotHeightVal . $timeslotHeightUnit;
        $timeRows = $this->buildTimeRows($times, $isTwelveHourFormat);

        $dates = array_keys($aEvents);
        $eventDate = $dates[0] ?? '';
        $eventDateYmd = $eventDate !== ''
            ? substr($eventDate, 0, 4) . substr($eventDate, 5, 2) . substr($eventDate, 8, 2)
            : '';

        // Clinic-wide holiday (catid 6) or closed (catid 7) blocks new appointments
        // in provider columns via full-height event overlays. Surface the same
        // flag so the time gutter can refuse newEvt / direct-select create.
        $isHolidayDay = $this->dayHasHolidayOrClosed($aEvents[$eventDate] ?? []);

        $providersGrid = [];
        $hasVisitList = false;
        foreach ($providers as $provider) {
            $providerId = self::providerId($provider);

            // Patients shown on a Visit List leave the timed grid; their blocks show the list.
            $visitListColumn = VisitListDayColumn::build(
                $this->viewModel,
                $aEvents[$eventDate] ?? [],
                $visitLists,
                $providerId,
                $eventDate,
                $eventDateYmd,
                $appointmentStatuses,
                $isTwelveHourFormat,
                $pcFacility,
                $intervalMinutes
            );
            $rawDayEvents = $visitListColumn->gridEvents;

            $overlapPositions = $visitListColumn->overlapPositions(
                fn (array $events): array => $this->viewModel->detectEventOverlap($events, $times, $intervalMinutes, $providerId),
                $intervalMinutes
            );

            $decoratedEvents = $this->decorateDayScreenEvents(
                $rawDayEvents,
                $eventDateYmd,
                $eventDate,
                $providerId,
                $pcFacility,
                $times,
                $intervalMinutes,
                $clinicStartMin,
                $clinicEndMin,
                $timeslotHeightVal,
                $timeslotHeightUnit,
                $overlapPositions,
                $calendarApptStyle,
                $tplImagePath,
                $webroot,
                $isTwelveHourFormat
            );
            $decoratedEvents = self::attachVisitLists($decoratedEvents, $visitListColumn->lists);
            $decoratedEvents = self::attachHoverCards($decoratedEvents, $rawDayEvents, $hoverCards, $eventDate);

            $providersGrid[] = [
                'id'              => $providerId,
                'fname'           => is_string($provider['fname'] ?? null) ? $provider['fname'] : '',
                'lname'           => is_string($provider['lname'] ?? null) ? $provider['lname'] : '',
                'username'        => is_string($provider['username'] ?? null) ? $provider['username'] : '',
                'classForWeekend' => 'work-day',
                'events'          => $decoratedEvents,
            ];
        }

        $selectableFacilities = self::selectableFacilities($facilities, $pcFacility);

        return [
            'viewtype'                => 'day',
            'Date'                    => $dateYmd,
            'dayHeaderLabel'          => $dayHeaderLabel,
            'isToday'                 => $isToday,
            'PREV_DAY_URL'            => $prevDayUrl,
            'NEXT_DAY_URL'            => $nextDayUrl,
            'chevron_icon_left'       => $chevronIconLeft,
            'chevron_icon_right'      => $chevronIconRight,
            'dowList'                 => $this->viewModel->dayOfWeekList(),
            'A_SHORT_DAY_NAMES'       => $shortDayNames,
            'prevMonth'               => $prevMonthYmd,
            'nextMonth'               => $nextMonthYmd,
            'prevMonthName'           => $prevMonthName,
            'nextMonthName'           => $nextMonthName,
            'currentMiniCal'          => $currentMini,
            'monthSelectorHtml'       => $monthSelectorHtml,
            'showFacilitySelect'      => self::showFacilitySelect($selectableFacilities, $showAllFacilitiesOption),
            'showAllFacilitiesOption' => $showAllFacilitiesOption,
            'pc_facility'             => $pcFacility,
            'facilities'              => self::sanitizeFacilityColors($selectableFacilities),
            'provinfo'                => $provinfo,
            'selectedUsernames'       => $selectedUsernames,
            'timeRows'                => $timeRows,
            'timeslotCss'             => $timeslotCss,
            'timeslotHeightVal'       => $timeslotHeightVal,
            'isHolidayDay'            => $isHolidayDay,
            'providers'               => $providersGrid,
            'webroot'                 => $webroot,
        ];
    }

    /**
     * Build the render-data array for `week/ajax_template.html.twig`.
     *
     * Similar to day-screen but with 7 day-columns per provider. Each
     * column gets the same per-event treatment day-screen does
     * (geometry, overlap, IN-event two-DIV), with the week-specific
     * apptToggle class suffix on the wrapping span.
     *
     * @param  array<string, list<array<string, mixed>>> $aEvents
     * @param  list<array<string, mixed>>                $providers
     * @param  list<array<string, mixed>>                $provinfo
     * @param  list<array<string, mixed>>                $facilities
     * @param  list<array{hour: int|string, minute: int|string, mer?: string}> $times
     * @param  list<string>                              $shortDayNames
     * @param  ?VisitListSchedule                        $visitLists  the week's Visit Lists; null shows none
     * @param  array<string, AppointmentStatus>          $appointmentStatuses apptstat titles and colors by option_id
     *
     * @return array<string, mixed>
     */
    public function buildWeekScreenRenderData(
        array $aEvents,
        array $providers,
        array $provinfo,
        array $facilities,
        array $times,
        int $intervalMinutes,
        string $dateYmd,
        array $shortDayNames,
        int $pcFacility,
        int $calendarApptStyle,
        string $tplImagePath,
        string $webroot,
        string $prevWeekUrl,
        string $nextWeekUrl,
        string $chevronIconLeft,
        string $chevronIconRight,
        string $monthSelectorHtml,
        bool $showAllFacilitiesOption,
        string $weekHeaderLabel,
        bool $isTwelveHourFormat,
        string $apptToggle = '',
        ?VisitListSchedule $visitLists = null,
        array $appointmentStatuses = []
    ): array {
        $year = substr($dateYmd, 0, 4);
        $month = substr($dateYmd, 4, 2);
        $hoverCards = new CalendarHoverCard($appointmentStatuses, $isTwelveHourFormat);
        $currentMini = $this->viewModel->buildMiniCalendar("{$year}-{$month}-15", $dateYmd);

        $isToday = $dateYmd === date('Ymd');
        $selectedUsernames = $this->extractSelectedUsernames($providers);

        $cDay = (int) substr($dateYmd, 6, 2);
        $cMonth = (int) $month;
        $cYear = (int) $year;
        $prevMonthYmd = $this->computeAdjacentMonth($cYear, $cMonth, $cDay, -1);
        $nextMonthYmd = $this->computeAdjacentMonth($cYear, $cMonth, $cDay, 1);
        $prevMonthName = $this->ymdMonthName($prevMonthYmd);
        $nextMonthName = $this->ymdMonthName($nextMonthYmd);

        $firstTime = $times[0] ?? ['hour' => 0, 'minute' => 0];
        $lastTime = $times[count($times) - 1] ?? ['hour' => 0, 'minute' => 0];
        $clinicStartMin = ((int) $firstTime['hour']) * 60 + ((int) $firstTime['minute']);
        $clinicEndMin = ((int) $lastTime['hour']) * 60 + ((int) $lastTime['minute']);

        $timeslotHeightVal = 20;
        $timeslotHeightUnit = 'px';
        $timeslotCss = $timeslotHeightVal . $timeslotHeightUnit;
        $timeRows = $this->buildTimeRows($times, $isTwelveHourFormat);

        // Week time gutter uses the focused Date for newEvt(); block when that day is a holiday.
        $focusDateKey = null;
        foreach (array_keys($aEvents) as $columnDate) {
            $columnYmd = substr($columnDate, 0, 4) . substr($columnDate, 5, 2) . substr($columnDate, 8, 2);
            if ($columnYmd === $dateYmd) {
                $focusDateKey = $columnDate;
                break;
            }
        }
        $isHolidayDay = $focusDateKey !== null && $this->dayHasHolidayOrClosed($aEvents[$focusDateKey] ?? []);

        $providersGrid = [];
        foreach ($providers as $provider) {
            $providerId = self::providerId($provider);

            $dayColumns = [];
            foreach ($aEvents as $columnDate => $dateEvents) {
                $columnTs = strtotime($columnDate);
                if ($columnTs === false) {
                    continue;
                }
                $columnYmd = substr($columnDate, 0, 4) . substr($columnDate, 5, 2) . substr($columnDate, 8, 2);
                $dayOfWeek = (int) date('w', $columnTs);
                $isWeekend = $dayOfWeek === 0 || $dayOfWeek === 6;

                // Patients shown on a Visit List leave the timed grid; their blocks show the list.
                $visitListColumn = VisitListDayColumn::build(
                    $this->viewModel,
                    $dateEvents,
                    $visitLists,
                    $providerId,
                    $columnDate,
                    $columnYmd,
                    $appointmentStatuses,
                    $isTwelveHourFormat,
                    $pcFacility,
                    $intervalMinutes
                );
                $gridEvents = $visitListColumn->gridEvents;

                $overlapPositions = $visitListColumn->overlapPositions(
                    fn (array $events): array => $this->viewModel->detectEventOverlap($events, $times, $intervalMinutes, $providerId),
                    $intervalMinutes
                );

                $columnEvents = $this->decorateWeekScreenEvents(
                    $gridEvents,
                    $columnYmd,
                    $columnDate,
                    $providerId,
                    $pcFacility,
                    $times,
                    $intervalMinutes,
                    $clinicStartMin,
                    $clinicEndMin,
                    $timeslotHeightVal,
                    $timeslotHeightUnit,
                    $overlapPositions,
                    $calendarApptStyle,
                    $tplImagePath,
                    $webroot,
                    $apptToggle,
                    $isTwelveHourFormat
                );

                $dayColumns[] = [
                    'dateYmd'         => $columnYmd,
                    'dateAttrTitle'   => date('d M Y', $columnTs),
                    'gotoUrl'         => $webroot . '/interface/main/calendar/index.php?' . QueryString::build([
                        'module' => 'PostCalendar',
                        'func' => 'view',
                        'viewtype' => 'day',
                        'Date' => $columnYmd,
                        'pc_username' => '',
                        'pc_category' => '',
                        'pc_topic' => '',
                    ]),
                    'dayHeaderLabel'  => date('D m/d', $columnTs),
                    'classForWeekend' => $isWeekend ? 'weekend-day' : 'work-day',
                    'isCurrentDay'    => $columnYmd === $dateYmd,
                    'isHolidayDay'    => $this->dayHasHolidayOrClosed($dateEvents),
                    'events'          => self::attachHoverCards(
                        self::attachVisitLists($columnEvents, $visitListColumn->lists),
                        $gridEvents,
                        $hoverCards,
                        (string) $columnDate
                    ),
                ];
            }

            $providersGrid[] = [
                'id'         => $providerId,
                'fname'      => is_string($provider['fname'] ?? null) ? $provider['fname'] : '',
                'lname'      => is_string($provider['lname'] ?? null) ? $provider['lname'] : '',
                'username'   => is_string($provider['username'] ?? null) ? $provider['username'] : '',
                'dayColumns' => $dayColumns,
            ];
        }

        $selectableFacilities = self::selectableFacilities($facilities, $pcFacility);

        return [
            'viewtype'                => 'week',
            'Date'                    => $dateYmd,
            'weekHeaderLabel'         => $weekHeaderLabel,
            'isToday'                 => $isToday,
            'PREV_WEEK_URL'           => $prevWeekUrl,
            'NEXT_WEEK_URL'           => $nextWeekUrl,
            'chevron_icon_left'       => $chevronIconLeft,
            'chevron_icon_right'      => $chevronIconRight,
            'dowList'                 => $this->viewModel->dayOfWeekList(),
            'A_SHORT_DAY_NAMES'       => $shortDayNames,
            'prevMonth'               => $prevMonthYmd,
            'nextMonth'               => $nextMonthYmd,
            'prevMonthName'           => $prevMonthName,
            'nextMonthName'           => $nextMonthName,
            'currentMiniCal'          => $currentMini,
            'monthSelectorHtml'       => $monthSelectorHtml,
            'showFacilitySelect'      => self::showFacilitySelect($selectableFacilities, $showAllFacilitiesOption),
            'showAllFacilitiesOption' => $showAllFacilitiesOption,
            'pc_facility'             => $pcFacility,
            'facilities'              => self::sanitizeFacilityColors($selectableFacilities),
            'provinfo'                => $provinfo,
            'selectedUsernames'       => $selectedUsernames,
            'timeRows'                => $timeRows,
            'timeslotCss'             => $timeslotCss,
            'timeslotHeightVal'       => $timeslotHeightVal,
            'isHolidayDay'            => $isHolidayDay,
            'providers'               => $providersGrid,
            'webroot'                 => $webroot,
        ];
    }

    /**
     * Decorate one day's events for one provider in week-screen. Same
     * structure as decorateDayScreenEvents but calls
     * buildWeekScreenEventContent (which adds the apptToggle wrapper
     * suffix and the show-appointment toggle anchor for patient appts).
     *
     * @param  list<array<string, mixed>> $events
     * @param  list<array{hour: int|string, minute: int|string}> $times
     * @param  array<int|string, array{width: float, leftpos: float}> $overlapPositions
     * @return list<array<string, mixed>>
     */
    private function decorateWeekScreenEvents(
        array $events,
        string $eventDateYmd,
        string $eventDate,
        int $providerId,
        int $pcFacility,
        array $times,
        int $intervalMinutes,
        int $clinicStartMin,
        int $clinicEndMin,
        int $timeslotHeightVal,
        string $timeslotHeightUnit,
        array $overlapPositions,
        int $calendarApptStyle,
        string $tplImagePath,
        string $webroot,
        string $apptToggle,
        bool $isTwelveHourFormat
    ): array {
        $decorated = [];
        $firstTimeSlot = $times[0] ?? ['hour' => 0, 'minute' => 0];

        foreach ($events as $rawEvent) {
            $aidRaw = $rawEvent['aid'] ?? null;
            $aid = is_int($aidRaw) || is_string($aidRaw) ? (int) $aidRaw : 0;
            if ($aid !== 0 && $aid !== $providerId) {
                continue;
            }

            $eidRaw = $rawEvent['eid'] ?? null;
            if (!is_int($eidRaw) && !is_string($eidRaw)) {
                continue;
            }
            if ($eidRaw === '' || $eidRaw === 0) {
                continue;
            }

            $event = $this->viewModel->normalizeAllDayEvent(
                $rawEvent,
                $firstTimeSlot,
                $clinicStartMin,
                $clinicEndMin
            );
            $event = $this->viewModel->extendInEventDuration(
                $event,
                $events,
                $providerId,
                $clinicEndMin
            );

            $startTime = is_string($event['startTime'] ?? null) ? $event['startTime'] : '00:00:00';
            $startMin = $this->viewModel->startTimeToMinutes($startTime);
            $durationSecRaw = $event['duration'] ?? 0;
            $durationSec = is_int($durationSecRaw) || is_string($durationSecRaw) ? (int) $durationSecRaw : 0;
            $durationMin = (int) ($durationSec / 60);

            $geometry = $this->viewModel->computeEventGeometry(
                $startMin,
                $durationMin,
                $clinicStartMin,
                $intervalMinutes,
                $timeslotHeightVal,
                $timeslotHeightUnit
            );

            $catidRaw = $event['catid'] ?? 0;
            $catid = is_int($catidRaw) || is_string($catidRaw) ? (int) $catidRaw : 0;
            $evtClass = $this->viewModel->eventClassForCategory($catid);
            $overrideRaw = $event['eventViewClass'] ?? null;
            if (is_string($overrideRaw)) {
                $evtClass = $overrideRaw;
            }

            $position = $overlapPositions[$eidRaw] ?? null;
            $divWidthCss = $position !== null ? 'width: ' . $position['width'] . '%' : '';
            $divLeftCss = $position !== null ? 'left: ' . $position['leftpos'] . '%' : '';

            // i18n decoration before content build (see month-screen).
            $event = $this->addI18nDateDecoration($event, $eventDate);

            $built = $this->viewModel->buildWeekScreenEventContent(
                $event,
                $calendarApptStyle,
                $tplImagePath,
                $webroot,
                $isTwelveHourFormat,
                $apptToggle
            );
            if ($built['extraClass'] !== '') {
                $evtClass .= $built['extraClass'];
            }

            $catcolor = is_string($event['catcolor'] ?? null) ? $event['catcolor'] : '';
            $facilityRow = is_array($event['facility_row'] ?? null) ? $event['facility_row'] : null;
            $facilityId = is_array($facilityRow) && isset($facilityRow['id'])
                ? (is_int($facilityRow['id']) || is_string($facilityRow['id']) ? (int) $facilityRow['id'] : 0)
                : 0;
            $display = $this->applyFacilityFilterDispatch(
                $pcFacility,
                $facilityId,
                $catcolor,
                $built['content'],
                $facilityRow
            );

            $pccattype = self::categoryTypeToken($event['pccattype'] ?? null);

            $entry = [
                'eid'                => $eidRaw,
                'catid'              => $catid,
                'eventDate'          => $eventDateYmd,
                'pccattype'          => $pccattype,
                'evtClass'           => $evtClass,
                'displayBgColor'     => $display['displayBgColor'],
                'displayContentHtml' => $display['displayContentHtml'],
                'tooltip'            => $built['tooltip'],
                'evtTopCss'          => $geometry['top'],
                'evtHeightCss'       => $geometry['height'],
                'divWidthCss'        => $divWidthCss,
                'divLeftCss'         => $divLeftCss,
            ];

            if ($catid === 2) {
                $inLabelTopPx = ($geometry['startInterval'] - 1) * $timeslotHeightVal;
                $entry['inLabelTopCss']    = $inLabelTopPx . $timeslotHeightUnit;
                $entry['inLabelHeightCss'] = $timeslotHeightVal . $timeslotHeightUnit;
                $startM = substr($startTime, 3, 2);
                $dispStartH = $this->viewModel->displayStartHour($startTime, false);
                $entry['inLabelContent']   = attr($dispStartH . ':' . $startM) . ' ' . $built['content'];
            }

            $decorated[] = $entry;
        }

        return $decorated;
    }

    /**
     * Decorate one day's events for one provider in day-screen.
     * Runs the full per-event pipeline (normalize, IN-extend, geometry,
     * overlap) plus the 3-way facility filter and the IN-event two-DIV
     * pattern bits.
     *
     * @param  list<array<string, mixed>> $events
     * @param  list<array{hour: int|string, minute: int|string}> $times
     * @param  array<int|string, array{width: float, leftpos: float}> $overlapPositions
     * @return list<array<string, mixed>>
     */
    private function decorateDayScreenEvents(
        array $events,
        string $eventDateYmd,
        string $eventDate,
        int $providerId,
        int $pcFacility,
        array $times,
        int $intervalMinutes,
        int $clinicStartMin,
        int $clinicEndMin,
        int $timeslotHeightVal,
        string $timeslotHeightUnit,
        array $overlapPositions,
        int $calendarApptStyle,
        string $tplImagePath,
        string $webroot,
        bool $isTwelveHourFormat
    ): array {
        $decorated = [];
        $firstTimeSlot = $times[0] ?? ['hour' => 0, 'minute' => 0];

        foreach ($events as $rawEvent) {
            $aidRaw = $rawEvent['aid'] ?? null;
            $aid = is_int($aidRaw) || is_string($aidRaw) ? (int) $aidRaw : 0;
            if ($aid !== 0 && $aid !== $providerId) {
                continue;
            }

            $eidRaw = $rawEvent['eid'] ?? null;
            if (!is_int($eidRaw) && !is_string($eidRaw)) {
                continue;
            }
            if ($eidRaw === '' || $eidRaw === 0) {
                continue;
            }

            $event = $this->viewModel->normalizeAllDayEvent(
                $rawEvent,
                $firstTimeSlot,
                $clinicStartMin,
                $clinicEndMin
            );
            $event = $this->viewModel->extendInEventDuration(
                $event,
                $events,
                $providerId,
                $clinicEndMin
            );

            $startTime = is_string($event['startTime'] ?? null) ? $event['startTime'] : '00:00:00';
            $startMin = $this->viewModel->startTimeToMinutes($startTime);
            $durationSecRaw = $event['duration'] ?? 0;
            $durationSec = is_int($durationSecRaw) || is_string($durationSecRaw) ? (int) $durationSecRaw : 0;
            $durationMin = (int) ($durationSec / 60);

            $geometry = $this->viewModel->computeEventGeometry(
                $startMin,
                $durationMin,
                $clinicStartMin,
                $intervalMinutes,
                $timeslotHeightVal,
                $timeslotHeightUnit
            );

            $catidRaw = $event['catid'] ?? 0;
            $catid = is_int($catidRaw) || is_string($catidRaw) ? (int) $catidRaw : 0;
            $evtClass = $this->viewModel->eventClassForCategory($catid);
            $overrideRaw = $event['eventViewClass'] ?? null;
            if (is_string($overrideRaw)) {
                $evtClass = $overrideRaw;
            }

            $position = $overlapPositions[$eidRaw] ?? null;
            $divWidthCss = $position !== null ? 'width: ' . $position['width'] . '%' : '';
            $divLeftCss = $position !== null ? 'left: ' . $position['leftpos'] . '%' : '';

            // i18n decoration before content build (see month-screen).
            $event = $this->addI18nDateDecoration($event, $eventDate);

            $built = $this->viewModel->buildDayScreenEventContent(
                $event,
                $calendarApptStyle,
                $tplImagePath,
                $webroot,
                $isTwelveHourFormat
            );
            // Append the group class if the content builder flagged it.
            if ($built['extraClass'] !== '') {
                $evtClass .= $built['extraClass'];
            }

            // 3-way facility-filter dispatch (same shape as month-screen).
            $catcolor = is_string($event['catcolor'] ?? null) ? $event['catcolor'] : '';
            $facilityRow = is_array($event['facility_row'] ?? null) ? $event['facility_row'] : null;
            $facilityId = is_array($facilityRow) && isset($facilityRow['id'])
                ? (is_int($facilityRow['id']) || is_string($facilityRow['id']) ? (int) $facilityRow['id'] : 0)
                : 0;
            $display = $this->applyFacilityFilterDispatch(
                $pcFacility,
                $facilityId,
                $catcolor,
                $built['content'],
                $facilityRow
            );

            $pccattype = self::categoryTypeToken($event['pccattype'] ?? null);

            $entry = [
                'eid'                => $eidRaw,
                'catid'              => $catid,
                'eventDate'          => $eventDateYmd,
                'pccattype'          => $pccattype,
                'evtClass'           => $evtClass,
                'displayBgColor'     => $display['displayBgColor'],
                'displayContentHtml' => $display['displayContentHtml'],
                'tooltip'            => $built['tooltip'],
                'evtTopCss'          => $geometry['top'],
                'evtHeightCss'       => $geometry['height'],
                'divWidthCss'        => $divWidthCss,
                'divLeftCss'         => $divLeftCss,
            ];

            if ($catid === 2) {
                $inLabelTopPx = ($geometry['startInterval'] - 1) * $timeslotHeightVal;
                $entry['inLabelTopCss']    = $inLabelTopPx . $timeslotHeightUnit;
                $entry['inLabelHeightCss'] = $timeslotHeightVal . $timeslotHeightUnit;
                $startM = substr($startTime, 3, 2);
                $dispStartH = $this->viewModel->displayStartHour($startTime, $isTwelveHourFormat);
                $entry['inLabelContent']   = attr($dispStartH . ':' . $startM) . ' ' . $built['content'];
            }

            $decorated[] = $entry;
        }

        return $decorated;
    }

    /**
     * Extract the list of provider usernames from the selected-providers
     * input. Used by screen views to preselect the right options in the
     * multi-select picker.
     *
     * @param  list<array<string, mixed>> $providers
     * @return list<string>
     */
    private function extractSelectedUsernames(array $providers): array
    {
        $names = [];
        foreach ($providers as $provider) {
            $uname = $provider['username'] ?? null;
            if (is_string($uname)) {
                $names[] = $uname;
            }
        }
        return $names;
    }

    /**
     * Format the localized month name of a YYYYMMDD string for the
     * mini-cal prev/next title attributes.
     */
    private function ymdMonthName(string $ymd): string
    {
        $ts = strtotime($ymd);
        return $ts !== false ? date('F', $ts) : '';
    }

    /**
     * 3-way facility filter dispatch shared by all three screen
     * decorators. Computes the displayBgColor + displayContentHtml
     * pair the templates render:
     *
     *  - pc_facility == 0 (no filter) → catcolor bg, full content
     *  - pc_facility == event's facility → catcolor bg, full content
     *  - else (event's facility doesn't match selected) → greyed-out
     *    bg and a placeholder span showing the facility name in red
     *
     * @param  ?array<mixed> $facilityRow
     * @return array{displayBgColor: string, displayContentHtml: string}
     */
    private function applyFacilityFilterDispatch(
        int $pcFacility,
        int $eventFacilityId,
        string $catcolor,
        string $contentHtml,
        ?array $facilityRow
    ): array {
        if ($pcFacility === 0 || $pcFacility === $eventFacilityId) {
            return ['displayBgColor' => self::sanitizeCssColor($catcolor), 'displayContentHtml' => $contentHtml];
        }

        $facilityName = is_array($facilityRow) && is_string($facilityRow['name'] ?? null)
            ? $facilityRow['name']
            : '';
        return [
            'displayBgColor'     => 'var(--gray300)',
            'displayContentHtml' => "<span class='text-center text-danger'>" . attr($facilityName) . '</span>',
        ];
    }

    /**
     * The facilities the calendar offers: the active ones, plus the selected one even if it has
     * since been deactivated, so the picker still shows what the calendar is filtered on.
     *
     * Rows without an `inactive` key count as active.
     *
     * @param  list<array<string, mixed>> $facilities
     * @return list<array<string, mixed>>
     */
    private static function selectableFacilities(array $facilities, int $pcFacility): array
    {
        $result = [];
        foreach ($facilities as $facility) {
            $id = $facility['id'] ?? null;
            $isSelected = is_numeric($id) && (int) $id === $pcFacility;
            if (self::isInactiveFacility($facility) && !$isSelected) {
                continue;
            }
            $result[] = $facility;
        }
        return $result;
    }

    /**
     * Whether the calendar shows its facility picker: when there is more than one facility to
     * choose from, or when the only one left is the selected facility, since deactivated, and
     * "All Facilities" is offered to clear that selection.
     *
     * @param  list<array<string, mixed>> $selectableFacilities
     */
    private static function showFacilitySelect(array $selectableFacilities, bool $showAllFacilitiesOption): bool
    {
        if (count($selectableFacilities) > 1) {
            return true;
        }
        if (!$showAllFacilitiesOption) {
            return false;
        }
        foreach ($selectableFacilities as $facility) {
            if (self::isInactiveFacility($facility)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a facility row is marked inactive; the database hands the flag back as an int or a string.
     *
     * @param  array<string, mixed> $facility
     */
    private static function isInactiveFacility(array $facility): bool
    {
        $inactive = $facility['inactive'] ?? 0;
        return $inactive === 1 || $inactive === '1';
    }

    /**
     * Sanitize the `color` field of each facility row so the templates
     * can safely embed it into inline style attributes.
     *
     * @param  list<array<string, mixed>> $facilities
     * @return list<array<string, mixed>>
     */
    private static function sanitizeFacilityColors(array $facilities): array
    {
        $result = [];
        foreach ($facilities as $facility) {
            $colorRaw = $facility['color'] ?? '';
            $facility['color'] = is_string($colorRaw) ? self::sanitizeCssColor($colorRaw) : '';
            $result[] = $facility;
        }
        return $result;
    }

    /**
     * Validate a DB-backed color string for safe inclusion in inline
     * style attributes. Accepts:
     *
     *   - #RGB, #RRGGBB, #RRGGBBAA (with or without leading '#')
     *   - simple lowercase named colors (limited to the CSS color
     *     keywords actually used by the calendar UI)
     *
     * Anything else (untrusted CSS, e.g. `red; background-image:url(...)`)
     * is dropped to the empty string, which Twig will then render as
     * `background-color: ;` — visually equivalent to "no color" rather
     * than letting an admin escape into the surrounding style.
     */
    public static function sanitizeCssColor(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }
        if (preg_match('/^#?[0-9a-fA-F]{3}$/', $trimmed)) {
            return str_starts_with($trimmed, '#') ? $trimmed : '#' . $trimmed;
        }
        if (preg_match('/^#?[0-9a-fA-F]{6}$/', $trimmed)) {
            return str_starts_with($trimmed, '#') ? $trimmed : '#' . $trimmed;
        }
        if (preg_match('/^#?[0-9a-fA-F]{8}$/', $trimmed)) {
            return str_starts_with($trimmed, '#') ? $trimmed : '#' . $trimmed;
        }
        // A short allowlist of named colors the calendar UI uses.
        $namedColors = [
            'transparent', 'inherit', 'currentcolor',
            'red', 'green', 'blue', 'yellow', 'orange', 'purple',
            'black', 'white', 'gray', 'grey', 'lightgray', 'lightgrey',
            'pink', 'lightblue', 'lightgreen', 'lightyellow',
        ];
        if (in_array(strtolower($trimmed), $namedColors, true)) {
            return strtolower($trimmed);
        }
        return '';
    }

    /**
     * Decorate an event with i18n-formatted date fields the content
     * builders expect on their event input:
     *
     *  - `tooltip_date_prefix`: dateformat() with day-of-week — respects
     *    user language (Swedish/Dutch/German/Hebrew/Spanish use day-month-year
     *    ordering vs English month-day-year, day and month names localized).
     *  - `patient_dob`: oeFormatShortDate() — respects user's
     *    date_display_format global (0=YYYY-MM-DD, 1=MM/DD/YYYY, 2=DD/MM/YYYY).
     *
     * Both overwrite anything already on the event. The legacy templates
     * computed both inline in [-php-] blocks; this method centralizes them
     * so the three screen decorators don't each have to duplicate the
     * calls.
     *
     * @param  array<string, mixed> $event
     * @return array<string, mixed>
     */
    private function addI18nDateDecoration(array $event, string $eventDate): array
    {
        $dateTs = strtotime($eventDate);
        $event['tooltip_date_prefix'] = $dateTs !== false ? dateformat($dateTs, true) : '';

        $rawDob = $event['patient_dob'] ?? null;
        if (is_string($rawDob) && $rawDob !== '') {
            $event['patient_dob'] = oeFormatShortDate($rawDob);
        }

        return $event;
    }

    /**
     * True when the day carries a clinic holiday (catid 6) or closed (catid 7)
     * event. Those categories paint full-column overlays that block creating
     * appointments on provider schedules; the time gutter needs the same signal.
     *
     * @param  list<array<string, mixed>> $events
     */
    private function dayHasHolidayOrClosed(array $events): bool
    {
        foreach ($events as $event) {
            $catidRaw = $event['catid'] ?? 0;
            $catid = is_int($catidRaw) || is_string($catidRaw) ? (int) $catidRaw : 0;
            if ($catid === 6 || $catid === 7) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build the timeRows structure for timed-view templates. Each row
     * carries the consumer-formatted displayLabel + isOnTheHour bool
     * + startampm (1=am, 2=pm) for the newEvt() onclick handler.
     *
     * @param  list<array{hour: int|string, minute: int|string, mer?: string}> $times
     * @return list<array{hour:int, minute:int, startampm:int, isOnTheHour:bool, displayLabel:string}>
     */
    private function buildTimeRows(array $times, bool $isTwelveHourFormat): array
    {
        $rows = [];
        foreach ($times as $slot) {
            $hourInt = (int) $slot['hour'];
            $minuteInt = (int) $slot['minute'];
            $minuteStr = sprintf('%02d', $minuteInt);
            $displayHour = $this->viewModel->displayStartHour(sprintf('%02d:00:00', $hourInt), $isTwelveHourFormat);
            $startampm = ($slot['mer'] ?? '') === 'pm' ? 2 : 1;
            $rows[] = [
                'hour'         => $hourInt,
                'minute'       => $minuteInt,
                'startampm'    => $startampm,
                'isOnTheHour'  => $minuteInt === 0,
                'displayLabel' => $displayHour . ':' . $minuteStr,
            ];
        }
        return $rows;
    }

    /**
     * Compute the previous- or next-month YYYYMMDD, staying on the same
     * day-of-month when possible (decrement day until checkdate accepts).
     * Mirrors the legacy:
     *     while (! checkdate($pMonth, $pDay, $pYear)) { $pDay--; }
     */
    private function computeAdjacentMonth(int $year, int $month, int $day, int $offset): string
    {
        $newMonth = $month + $offset;
        $newYear = $year;
        if ($newMonth < 1) {
            $newMonth = 12;
            $newYear--;
        } elseif ($newMonth > 12) {
            $newMonth = 1;
            $newYear++;
        }

        $newDay = $day;
        while ($newDay > 0 && !checkdate($newMonth, $newDay, $newYear)) {
            $newDay--;
        }
        if ($newDay < 1) {
            $newDay = 1;
        }

        return sprintf('%04d%02d%02d', $newYear, $newMonth, $newDay);
    }

    /**
     * Decorate one day's events for a single provider in week_print.
     * Skips events for other providers, skips empty eids, then applies
     * buildWeekPrintEventContent.
     *
     * @param  list<array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    private function decorateWeekPrintEventsForDay(
        array $events,
        string $date,
        int $providerId,
        int $calendarApptStyle,
        string $tplImagePath
    ): array {
        $decorated = [];
        $eventDateYmd = substr($date, 0, 4) . substr($date, 5, 2) . substr($date, 8, 2);

        foreach ($events as $event) {
            $aidRaw = $event['aid'] ?? null;
            $aid = is_int($aidRaw) || is_string($aidRaw) ? (int) $aidRaw : 0;
            if ($aid !== 0 && $aid !== $providerId) {
                continue;
            }

            $eidRaw = $event['eid'] ?? null;
            if (!is_int($eidRaw) && !is_string($eidRaw)) {
                continue;
            }
            if ($eidRaw === '' || $eidRaw === 0) {
                continue;
            }

            $catidRaw = $event['catid'] ?? 0;
            $catid = is_int($catidRaw) || is_string($catidRaw) ? (int) $catidRaw : 0;

            $evtClass = $this->viewModel->eventClassForCategory($catid);
            $overrideRaw = $event['eventViewClass'] ?? null;
            if (is_string($overrideRaw)) {
                $evtClass = $overrideRaw;
            }

            $bodyContent = $this->viewModel->buildWeekPrintEventContent(
                $event,
                $date,
                $calendarApptStyle,
                $tplImagePath
            );

            $decorated[] = [
                'eid'         => $eidRaw,
                'eventDate'   => $eventDateYmd,
                'evtClass'    => $evtClass,
                'catcolor'    => self::sanitizeCssColor(is_string($event['catcolor'] ?? null) ? $event['catcolor'] : ''),
                'bodyContent' => $bodyContent,
            ];
        }

        return $decorated;
    }

    /**
     * One provider's day of week_print events, with the patients shown on a Visit List
     * taken out and each list given to its block.
     *
     * @param  list<array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    private function decorateWeekPrintDay(
        array $events,
        string $date,
        int $providerId,
        int $calendarApptStyle,
        string $tplImagePath,
        ?VisitListSchedule $visitLists,
        bool $isTwelveHourFormat
    ): array {
        $visitListDay = VisitListDayColumn::build(
            $this->viewModel,
            $events,
            $visitLists,
            $providerId,
            $date,
            substr($date, 0, 4) . substr($date, 5, 2) . substr($date, 8, 2),
            [],
            $isTwelveHourFormat
        );
        return self::attachVisitLists(
            $this->decorateWeekPrintEventsForDay(
                $visitListDay->gridEvents,
                $date,
                $providerId,
                $calendarApptStyle,
                $tplImagePath
            ),
            $visitListDay->lists
        );
    }

    /**
     * Mark each Visit List block among a day's decorated events and give it its list, which
     * the templates show in place of the block's usual content.
     *
     * @param  list<array<string, mixed>> $decoratedEvents
     * @param  array<int, VisitListData>  $lists each shown list, keyed by its block's pc_eid
     * @return list<array<string, mixed>>
     */
    private static function attachVisitLists(array $decoratedEvents, array $lists): array
    {
        foreach ($decoratedEvents as $index => $event) {
            $eid = $event['eid'] ?? null;
            $list = is_int($eid) || is_string($eid) ? ($lists[$eid] ?? null) : null;
            if ($list !== null) {
                $decoratedEvents[$index]['evtClass'] = 'event_visit_list';
                $decoratedEvents[$index]['visitList'] = $list;
            }
        }
        return $decoratedEvents;
    }

    /**
     * Give each decorated event the hover box of the event it was built from; a Visit List
     * block gets its list's box.
     *
     * @param  list<array<string, mixed>> $decoratedEvents
     * @param  list<array<string, mixed>> $sourceEvents the events they were built from
     * @param  string                     $date         the date they are shown on (Y-m-d)
     * @return list<array<string, mixed>>
     */
    private static function attachHoverCards(array $decoratedEvents, array $sourceEvents, CalendarHoverCard $hoverCards, string $date): array
    {
        $sources = [];
        foreach ($sourceEvents as $event) {
            $eid = $event['eid'] ?? null;
            if (is_int($eid) || is_string($eid)) {
                $sources[(string) $eid] = $event;
            }
        }
        foreach ($decoratedEvents as $index => $event) {
            $eid = $event['eid'] ?? null;
            $list = $event['visitList'] ?? null;
            if (is_array($list) && isset($list['hover'])) {
                $decoratedEvents[$index]['hover'] = $list['hover'];
                continue;
            }
            $source = is_int($eid) || is_string($eid) ? ($sources[(string) $eid] ?? null) : null;
            if ($source !== null) {
                $decoratedEvents[$index]['hover'] = $hoverCards->forEvent($source, $date);
            }
        }
        return $decoratedEvents;
    }

    /**
     * A provider row's id; 0 when it has none.
     *
     * @param array<string, mixed> $provider
     */
    private static function providerId(array $provider): int
    {
        return LegacyInputNarrowing::intValue($provider['id'] ?? null);
    }
}
