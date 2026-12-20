<?php

/**
 * Isolated TotalScheduleController Test
 *
 * The Total Schedule page with the database replaced and a stand-in template: off with the
 * switch, today and the default days when nothing is asked, every provider the user may see
 * when none is chosen, providers the user may not see left out, a problem instead of a
 * schedule for refused dates, and days without patients left out.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Controllers\Interface\Calendar;

use DateTimeImmutable;
use Lcobucci\Clock\FrozenClock;
use OpenEMR\Appointment\Schedule\ScheduleAssembler;
use OpenEMR\Appointment\Schedule\ScheduleLoader;
use OpenEMR\Appointment\VisitList\VisitListService;
use OpenEMR\Controllers\Interface\Calendar\TotalScheduleController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class TotalScheduleControllerTest extends TestCase
{
    /** @var list<array{string, string, string, list<int|string>, int}> */
    private array $eventCalls = [];

    /** @var list<array<string, string>> */
    private array $events = [];

    private function controller(bool $enabled = true, int $defaultDays = 7, int $maxDays = 31): TotalScheduleController
    {
        $none = static fn(): array => [];
        $loader = new ScheduleLoader(
            new VisitListService(fetchRecords: $none, fetchEvents: $none),
            new ScheduleAssembler(),
            function (string $from, string $to, string $where, array $binds, int $nextX): array {
                $this->eventCalls[] = [$from, $to, $where, $binds, $nextX];
                return $this->events;
            },
            static function (string $sql, array $binds): array {
                if (str_contains($sql, 'FROM `users`') && str_contains($sql, '`id` IN')) {
                    // Provider 9 has no calendar.
                    $names = [7 => ['Pat', 'First'], 8 => ['Sam', 'Second']];
                    $rows = [];
                    foreach ($binds as $id) {
                        if (is_int($id) && isset($names[$id])) {
                            $rows[] = ['id' => (string) $id, 'fname' => $names[$id][0], 'lname' => $names[$id][1]];
                        }
                    }
                    return $rows;
                }
                if (str_contains($sql, 'FROM `users`')) {
                    return [['id' => '7'], ['id' => '8']];
                }
                if (str_contains($sql, 'FROM `patient_data`')) {
                    return [['pid' => '10', 'pubpid' => 'P10', 'fname' => 'Jane', 'mname' => '', 'lname' => 'Doe']];
                }
                return [];
            },
            static fn(string $title): string => $title,
            static fn(string $name): string => $name,
        );
        $twig = new Environment(new ArrayLoader([
            TotalScheduleController::TEMPLATE => '{{ problem ?? "none" }}|{{ form.from }}|{{ form.to }}|'
                . '{{ form.providers|join(",") }}|{{ form.choices|keys|join(",") }}|{{ form.maxDays }}|'
                . '{% if schedule is null %}no schedule{% else %}{{ schedule.appointmentCount }}:'
                . '{% for day in schedule.days %}{{ day.date }}={% for p in day.providers %}{{ p.id }}{% endfor %};{% endfor %}{% endif %}',
        ]));
        return new TotalScheduleController(
            $loader,
            $twig,
            new FrozenClock(new DateTimeImmutable('2026-03-09 15:42')),
            $enabled,
            true,
            false,
            false,
            false,
            $defaultDays,
            $maxDays,
        );
    }

    /**
     * @param array<string, string|list<string>> $query
     */
    private function show(array $query, ?TotalScheduleController $controller = null): Response
    {
        return ($controller ?? $this->controller())->show(new Request($query));
    }

    /**
     * @return array<string, string>
     */
    private static function event(int $eid, string $date, string $provider): array
    {
        return [
            'pc_eid' => (string) $eid, 'pid' => '10', 'uprovider_id' => $provider, 'pc_eventDate' => $date,
            'pc_startTime' => '08:00:00', 'pc_catname' => 'Office Visit', 'pc_apptstatus' => '-',
            'pc_hometext' => '', 'pc_gid' => '0',
        ];
    }

    public function testOffWithTheSwitch(): void
    {
        $response = $this->show([], $this->controller(enabled: false));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame([], $this->eventCalls);
    }

    public function testNothingAskedShowsTodayForTheDefaultDaysAndEveryProvider(): void
    {
        $response = $this->show([], $this->controller(defaultDays: 3));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('none|2026-03-09|2026-03-11|7,8|7,8|31|0:', $response->getContent());
        self::assertSame('2026-03-09', $this->eventCalls[0][0]);
        self::assertSame('2026-03-11', $this->eventCalls[0][1]);
        self::assertSame(['7', '8'], $this->eventCalls[0][3]);
    }

    public function testBlankSettingsUseTheDefaults(): void
    {
        $response = $this->show([], $this->controller(defaultDays: 0, maxDays: 0));

        self::assertSame('none|2026-03-09|2026-03-15|7,8|7,8|31|0:', $response->getContent());
    }

    public function testDaysWithoutPatientsAreLeftOutAndNoNextAppointmentsAreRead(): void
    {
        $this->events = [self::event(1, '2026-03-09', '8'), self::event(2, '2026-03-11', '7')];

        $response = $this->show(['from' => '2026-03-09', 'to' => '2026-03-11', 'provider' => ['8', '7']]);

        self::assertSame('none|2026-03-09|2026-03-11|8,7|7,8|31|2:2026-03-09=8;2026-03-11=7;', $response->getContent());
        self::assertCount(1, $this->eventCalls);
    }

    public function testProvidersTheUserMayNotSeeAreLeftOut(): void
    {
        $response = $this->show(['from' => '2026-03-09', 'to' => '2026-03-09', 'provider' => ['9', '8']]);

        self::assertSame(['8'], $this->eventCalls[0][3]);
        self::assertStringStartsWith('none|2026-03-09|2026-03-09|8|', (string) $response->getContent());
    }

    public function testOnlyProvidersTheUserMayNotSeeShowsAProblem(): void
    {
        $response = $this->show(['provider' => ['9']]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('noProviders|2026-03-09|2026-03-15||7,8|31|no schedule', $response->getContent());
        self::assertSame([], $this->eventCalls);
    }

    public function testATooLongRangeShowsAProblemAndWhatWasTyped(): void
    {
        $response = $this->show(['from' => '2026-03-01', 'to' => '2026-04-15'], $this->controller(maxDays: 31));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('tooLong|2026-03-01|2026-04-15||7,8|31|no schedule', $response->getContent());
        self::assertSame([], $this->eventCalls);
    }

    public function testDatesNotUnderstoodShowAProblem(): void
    {
        $response = $this->show(['from' => 'yesterday']);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertStringStartsWith('notUnderstood|yesterday|', (string) $response->getContent());
    }

    public function testARangeThatEndsBeforeItStartsShowsAProblem(): void
    {
        $response = $this->show(['from' => '2026-03-09', 'to' => '2026-03-01']);

        self::assertStringStartsWith('endsBeforeStart|', (string) $response->getContent());
    }

    public function testTooManyAppointmentsShowsAProblem(): void
    {
        for ($eid = 1; $eid <= TotalScheduleController::MAX_APPOINTMENTS + 1; $eid++) {
            $this->events[] = self::event($eid, '2026-03-09', '7');
        }

        $response = $this->show(['from' => '2026-03-09', 'to' => '2026-03-09']);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringStartsWith('tooMany|', (string) $response->getContent());
    }
}
