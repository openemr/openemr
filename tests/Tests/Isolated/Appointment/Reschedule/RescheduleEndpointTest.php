<?php

/**
 * Isolated RescheduleEndpoint Test
 *
 * The POST the hover box's reschedule menu sends: the CSRF token, the appointment and two real
 * dates, answered with {saved} or an error status and a reason.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\Reschedule;

use OpenEMR\Appointment\Reschedule\RescheduleEndpoint;
use OpenEMR\Appointment\Reschedule\ScheduleWarning;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Group('isolated')]
final class RescheduleEndpointTest extends TestCase
{
    private FakeRescheduleStore $store;

    private FakeScheduleCheck $schedule;

    private bool $mayOverride = true;

    private string $today = FakeScheduleCheck::TODAY;

    protected function setUp(): void
    {
        $this->store = FakeRescheduleStore::single();
        $this->schedule = new FakeScheduleCheck();
    }

    private function endpoint(bool $followupIntervalShown = true, bool $hoverBoxOn = true, bool $dragDropOn = true): RescheduleEndpoint
    {
        $announced = [];
        [$reschedule, $change, $move] = $this->schedule->services($this->store, $announced, $this->today);
        return new RescheduleEndpoint(
            $reschedule,
            $change,
            $move,
            static fn(string $token): bool => $token === 'good-token',
            $this->mayOverride,
            $followupIntervalShown,
            $hoverBoxOn,
            $dragDropOn
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function post(array $body): Request
    {
        return Request::create('/interface/main/calendar/index.php', 'POST', $body + ['pc_reschedule' => '1']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(string $content): array
    {
        $decoded = json_decode($content, true);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function testAMoveIsSaved(): void
    {
        $response = $this->endpoint()->respond(self::post([
            'csrf_token_form' => 'good-token', 'eid' => '60', 'from' => '2026-03-09', 'to' => '2026-03-16',
        ]));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['saved' => true], self::json((string) $response->getContent()));
        $this->assertSame(['date 60 2026-03-09>2026-03-16'], $this->store->moves);
    }

    /**
     * @return array<string, array{array<string, mixed>, int, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedProvider(): array
    {
        $good = ['csrf_token_form' => 'good-token', 'eid' => '60', 'from' => '2026-03-09', 'to' => '2026-03-16'];
        return [
            'no token' => [['csrf_token_form' => null] + $good, 403, 'csrf'],
            'a wrong token' => [['csrf_token_form' => 'bad'] + $good, 403, 'csrf'],
            'a token array' => [['csrf_token_form' => ['good-token']] + $good, 403, 'csrf'],
            'no appointment' => [['eid' => null] + $good, 400, 'request'],
            'appointment 0' => [['eid' => '0'] + $good, 400, 'request'],
            'an appointment array' => [['eid' => ['60']] + $good, 400, 'request'],
            'a date that is not real' => [['to' => '2026-02-30'] + $good, 400, 'request'],
            'a date in another format' => [['to' => '03/16/2026'] + $good, 400, 'request'],
            'an unknown appointment' => [['eid' => '61'] + $good, 404, 'not_found'],
            'moved since' => [['from' => '2026-03-02'] + $good, 409, 'changed'],
            'the same date' => [['to' => '2026-03-09'] + $good, 400, 'unchanged'],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('refusedProvider')]
    public function testARefusedMove(array $body, int $status, string $reason): void
    {
        $response = $this->endpoint()->respond(self::post(array_filter($body, static fn(mixed $value): bool => $value !== null)));

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => $reason], self::json((string) $response->getContent()));
        $this->assertSame([], $this->store->moves);
    }

    public function testARepeatingAppointmentIsAConflict(): void
    {
        $this->store = FakeRescheduleStore::single(repeats: true);
        $response = $this->endpoint()->respond(self::post(['csrf_token_form' => 'good-token', 'eid' => '60', 'from' => '2026-03-09', 'to' => '2026-03-16']));

        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame('repeating', self::json((string) $response->getContent())['reason'] ?? null);
    }

    public function testAWarningAsksToSaveAnywayAndAnywaySaves(): void
    {
        $this->schedule = new FakeScheduleCheck(ScheduleWarning::Holiday);
        $move = ['csrf_token_form' => 'good-token', 'eid' => '60', 'from' => '2026-03-09', 'to' => '2026-03-16'];

        $response = $this->endpoint()->respond(self::post($move));
        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => 'holiday', 'confirm' => true], self::json((string) $response->getContent()));
        $this->assertSame([], $this->store->moves);

        $response = $this->endpoint()->respond(self::post($move + ['anyway' => '1']));
        $this->assertSame(['saved' => true], self::json((string) $response->getContent()));
        $this->assertSame(['date 60 2026-03-09>2026-03-16'], $this->store->moves);
    }

    public function testAUserWhoMayNotOverrideIsToldToChooseAnother(): void
    {
        $this->schedule = new FakeScheduleCheck(ScheduleWarning::SlotTaken);
        $this->mayOverride = false;

        $response = $this->endpoint()->respond(self::postChange(['field' => 'time', 'expect' => '09:30', 'value' => '10:00', 'anyway' => '1']));

        $this->assertSame(['saved' => false, 'reason' => 'slot_taken_choose'], self::json((string) $response->getContent()));
        $this->assertSame([], $this->store->moves);
    }

    public function testAProviderNotAvailableAsksBeforeALineChange(): void
    {
        $this->schedule = new FakeScheduleCheck(ScheduleWarning::ProviderUnavailable);

        $response = $this->endpoint()->respond(self::postChange(['field' => 'provider', 'expect' => '7', 'value' => '8']));

        $this->assertSame(['saved' => false, 'reason' => 'provider_unavailable', 'confirm' => true], self::json((string) $response->getContent()));
    }

    public function testAVisitAlreadySeenIsAConflict(): void
    {
        $this->store = FakeRescheduleStore::single(seen: true, status: '@', checkedIn: true);
        $response = $this->endpoint()->respond(self::post(['csrf_token_form' => 'good-token', 'eid' => '60', 'from' => '2026-03-09', 'to' => '2026-03-16', 'anyway' => '1']));

        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => 'seen'], self::json((string) $response->getContent()));
    }

    public function testAnAppointmentHeldByItsEncounterSaysSo(): void
    {
        $this->store = FakeRescheduleStore::single(seen: true);
        $response = $this->endpoint()->respond(self::post(['csrf_token_form' => 'good-token', 'eid' => '60', 'from' => '2026-03-09', 'to' => '2026-03-16', 'anyway' => '1']));

        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => 'has_encounter'], self::json((string) $response->getContent()));
    }

    public function testAPastVisitListBlockAsksAnyUserBeforeItMoves(): void
    {
        $this->store = FakeRescheduleStore::single(patientId: 0, isBlock: true);
        $this->today = '2026-03-10';
        $this->mayOverride = false;
        $move = ['csrf_token_form' => 'good-token', 'eid' => '60', 'from' => '2026-03-09', 'to' => '2026-03-16'];

        $asked = $this->endpoint()->respond(self::post($move));

        $this->assertSame(Response::HTTP_CONFLICT, $asked->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => 'past_block', 'confirm' => true], self::json((string) $asked->getContent()));
        $this->assertSame([], $this->store->moves);

        // Even a user who may not save over the calendar's warnings may answer yes.
        $saved = $this->endpoint()->respond(self::post($move + ['sure' => '1']));

        $this->assertSame(['saved' => true], self::json((string) $saved->getContent()));
        $this->assertSame(['block 60 2026-03-09>2026-03-16'], $this->store->moves);
    }

    public function testAYesToMovingAPastBlockStillAsksAboutAHoliday(): void
    {
        $this->store = FakeRescheduleStore::single(patientId: 0, isBlock: true);
        $this->schedule = new FakeScheduleCheck(ScheduleWarning::Holiday);
        $this->today = '2026-03-10';
        $move = ['csrf_token_form' => 'good-token', 'eid' => '60', 'from' => '2026-03-09', 'to' => '2026-03-16'];

        // anyway=1 answers the calendar's warnings, not the past block's question.
        $asked = $this->endpoint()->respond(self::post($move + ['anyway' => '1']));
        $this->assertSame(['saved' => false, 'reason' => 'past_block', 'confirm' => true], self::json((string) $asked->getContent()));

        $warned = $this->endpoint()->respond(self::post($move + ['sure' => '1']));
        $this->assertSame(['saved' => false, 'reason' => 'holiday', 'confirm' => true], self::json((string) $warned->getContent()));
        $this->assertSame([], $this->store->moves);

        $saved = $this->endpoint()->respond(self::post($move + ['sure' => '1', 'anyway' => '1']));
        $this->assertSame(['saved' => true], self::json((string) $saved->getContent()));
        $this->assertSame(['block 60 2026-03-09>2026-03-16'], $this->store->moves);
    }

    public function testAPastBlocksNewProviderAsksAnyUserInTheBoxAndInADrag(): void
    {
        $this->store = FakeRescheduleStore::single(patientId: 0, isBlock: true);
        $this->today = '2026-03-10';
        $this->mayOverride = false;
        $line = ['field' => 'provider', 'expect' => '7', 'value' => '8'];
        $drag = [
            'csrf_token_form' => 'good-token', 'pc_move' => '1', 'eid' => '60',
            'from' => '2026-03-09', 'from_time' => '09:30', 'from_provider' => '7',
            'to' => '2026-03-09', 'time' => '09:30', 'provider' => '8', 'position' => '',
        ];

        $asked = $this->endpoint()->respond(self::postChange($line));
        $this->assertSame(Response::HTTP_CONFLICT, $asked->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => 'past_block_provider', 'confirm' => true], self::json((string) $asked->getContent()));
        $dragAsked = $this->endpoint()->respond(self::post($drag));
        $this->assertSame(['saved' => false, 'reason' => 'past_block_provider', 'confirm' => true], self::json((string) $dragAsked->getContent()));
        $this->assertSame([], $this->store->moves);

        // Even a user who may not save over the calendar's warnings may answer yes.
        $saved = $this->endpoint()->respond(self::postChange($line + ['sure' => '1']));
        $this->assertSame(['saved' => true], self::json((string) $saved->getContent()));
        $dragged = $this->endpoint()->respond(self::post($drag + ['sure' => '1']));
        $this->assertSame(['saved' => true], self::json((string) $dragged->getContent()));
        $this->assertSame(['block provider 60 7>8', 'blockTo 60 2026-03-09 09:30 7>2026-03-09 09:30 8'], $this->store->moves);
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function postChange(array $body): Request
    {
        return Request::create('/interface/main/calendar/index.php', 'POST', $body + ['pc_change' => '1', 'csrf_token_form' => 'good-token', 'eid' => '60']);
    }

    public function testALineChangeIsSaved(): void
    {
        $response = $this->endpoint()->respond(self::postChange(['field' => 'provider', 'expect' => '7', 'value' => '8']));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['saved' => true], self::json((string) $response->getContent()));
        $this->assertSame(['provider 60 7>8'], $this->store->moves);
    }

    public function testAStatusChangeIsSaved(): void
    {
        $response = $this->endpoint()->respond(self::postChange(['field' => 'status', 'expect' => '-', 'value' => '@']));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['status 60 ->@'], $this->store->moves);
    }

    public function testACommentCanBeCleared(): void
    {
        $response = $this->endpoint()->respond(self::postChange(['field' => 'comment', 'expect' => 'Call first', 'value' => '']));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['comment 60 Call first>'], $this->store->moves);
    }

    public function testAFollowupIntervalCanBeCleared(): void
    {
        $response = $this->endpoint()->respond(self::postChange(['field' => 'followup', 'expect' => '4 wks', 'value' => '']));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['followup 60 4 wks>'], $this->store->moves);
    }

    public function testALineIsChangedOnlyForThePatientTheBoxShowed(): void
    {
        $other = $this->endpoint()->respond(self::postChange(['field' => 'followup', 'expect' => '4 wks', 'value' => '6 wks', 'pid' => '13']));
        $this->assertSame(Response::HTTP_CONFLICT, $other->getStatusCode());
        $this->assertSame([], $this->store->moves);

        $same = $this->endpoint()->respond(self::postChange(['field' => 'followup', 'expect' => '4 wks', 'value' => '6 wks', 'pid' => '12']));
        $this->assertSame(Response::HTTP_OK, $same->getStatusCode());
        $this->assertSame(['followup 60 4 wks>6 wks'], $this->store->moves);
    }

    public function testAFollowupIntervalIsNotChangedWhileTheBoxDoesNotShowIt(): void
    {
        $change = $this->endpoint(false)->respond(self::postChange(['field' => 'followup', 'expect' => '4 wks', 'value' => '6 wks']));
        $options = $this->endpoint(false)->respond(self::postChange(['field' => 'followup', 'options' => '1']));

        $this->assertSame(Response::HTTP_BAD_REQUEST, $change->getStatusCode());
        $this->assertSame(Response::HTTP_BAD_REQUEST, $options->getStatusCode());
        $this->assertSame([], $this->store->moves);
    }

    public function testAStopNumberCanBeSetAndCleared(): void
    {
        $this->store = FakeRescheduleStore::single(onVisitList: true);
        $set = $this->endpoint()->respond(self::postChange(['field' => 'stop', 'expect' => '', 'value' => '1']));
        $this->store = FakeRescheduleStore::single(onVisitList: true, stop: 1);
        $cleared = $this->endpoint()->respond(self::postChange(['field' => 'stop', 'expect' => '1', 'value' => '']));

        $this->assertSame(Response::HTTP_OK, $set->getStatusCode());
        $this->assertSame(Response::HTTP_OK, $cleared->getStatusCode());
        $this->assertSame(['stop 60 1> visitList'], $this->store->moves);
    }

    public function testAPatientTheListHasNotNumberedGetsAPlace(): void
    {
        $this->store = FakeRescheduleStore::single(onVisitList: true);
        $response = $this->endpoint()->respond(self::postChange(['field' => 'order', 'expect' => '', 'value' => '1']));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['order 60 >1 visitList'], $this->store->moves);
    }

    public function testATooLongCommentIsRefused(): void
    {
        $response = $this->endpoint()->respond(self::postChange(['field' => 'comment', 'expect' => 'Call first', 'value' => str_repeat('a', 1001)]));

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => 'too_long'], self::json((string) $response->getContent()));
    }

    public function testTheChoicesForALine(): void
    {
        $response = $this->endpoint()->respond(self::postChange(['field' => 'facility', 'options' => '1']));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame([
            'current' => '3',
            'options' => [
                ['value' => '3', 'label' => 'Main Clinic', 'text' => 'Main Clinic'],
                ['value' => '4', 'label' => 'East Clinic', 'text' => 'East Clinic'],
            ],
        ], self::json((string) $response->getContent()));
    }

    /**
     * @return array<string, array{array<string, mixed>, int, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedChangeProvider(): array
    {
        return [
            'a wrong token' => [['csrf_token_form' => 'bad', 'field' => 'provider', 'expect' => '7', 'value' => '8'], 403, 'csrf'],
            'an unknown line' => [['field' => 'date', 'expect' => '7', 'value' => '8'], 400, 'request'],
            'a line array' => [['field' => ['provider'], 'expect' => '7', 'value' => '8'], 400, 'request'],
            'no value' => [['field' => 'provider', 'expect' => '7'], 400, 'request'],
            'an empty value' => [['field' => 'provider', 'expect' => '7', 'value' => ''], 400, 'request'],
            'an empty expected provider' => [['field' => 'provider', 'expect' => '', 'value' => '8'], 400, 'request'],
            'an Order # with no place to go to' => [['field' => 'order', 'expect' => '', 'value' => ''], 400, 'request'],
            'an Order # taken away' => [['field' => 'order', 'expect' => '2', 'value' => ''], 400, 'request'],
            'changed since' => [['field' => 'provider', 'expect' => '8', 'value' => '7'], 409, 'changed'],
            'the same value' => [['field' => 'category', 'expect' => '5', 'value' => '5'], 400, 'unchanged'],
            'a value not offered' => [['field' => 'category', 'expect' => '5', 'value' => '99'], 400, 'unknown_choice'],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('refusedChangeProvider')]
    public function testARefusedChange(array $body, int $status, string $reason): void
    {
        $response = $this->endpoint()->respond(self::postChange($body));

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => $reason], self::json((string) $response->getContent()));
        $this->assertSame([], $this->store->moves);
    }

    public function testNoChoicesForAVisitListPatientsTime(): void
    {
        $this->store = FakeRescheduleStore::single(onVisitList: true);
        $response = $this->endpoint()->respond(self::postChange(['field' => 'time', 'options' => '1']));

        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame('not_changeable', self::json((string) $response->getContent())['reason'] ?? null);
    }

    public function testADragIsSaved(): void
    {
        $response = $this->endpoint()->respond(self::post([
            'csrf_token_form' => 'good-token', 'pc_move' => '1', 'eid' => '60',
            'from' => '2026-03-09', 'from_time' => '09:30', 'from_provider' => '7', 'from_duration' => '900',
            'to' => '2026-03-10', 'time' => '11:15', 'provider' => '8', 'position' => '',
        ]));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['saved' => true], self::json((string) $response->getContent()));
        $this->assertSame(['timed 60 2026-03-09 09:30 7>2026-03-10 11:15 8'], $this->store->moves);
    }

    public function testADragOfAnAppointmentLongerThanADayIsSaved(): void
    {
        // The appointment editor lets a timed appointment run 25 hours; the length it showed
        // still goes with the drag.
        $this->store = FakeRescheduleStore::single(duration: 90000);
        $response = $this->endpoint()->respond(self::post([
            'csrf_token_form' => 'good-token', 'pc_move' => '1', 'eid' => '60',
            'from' => '2026-03-09', 'from_time' => '09:30', 'from_provider' => '7', 'from_duration' => '90000',
            'to' => '2026-03-10', 'time' => '11:15', 'provider' => '8', 'position' => '',
        ]));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['saved' => true], self::json((string) $response->getContent()));
        $this->assertSame(['timed 60 2026-03-09 09:30 7>2026-03-10 11:15 8'], $this->store->moves);
    }

    public function testAnAppointmentLongerThanThirtyDaysGoesOnAListAndComesBackFromUndo(): void
    {
        // 31 days, which the appointment editor can save: it ends at 753:30:00.
        $this->store = FakeRescheduleStore::single(duration: 2678400);
        $this->store->listStarts['7 2026-03-09 08:00'] = '08:00';
        $response = $this->endpoint()->respond(self::post([
            'csrf_token_form' => 'good-token', 'pc_move' => '1', 'eid' => '60',
            'from' => '2026-03-09', 'from_time' => '09:30', 'from_provider' => '7', 'from_duration' => '2678400',
            'to' => '2026-03-09', 'time' => '08:00', 'provider' => '7', 'position' => '1',
        ]));

        $this->assertSame(['saved' => true], self::json((string) $response->getContent()));
        $this->assertSame(['list 60 2026-03-09 09:30 7>2026-03-09 08:00 7 #1'], $this->store->moves);

        $this->store = FakeRescheduleStore::single(onVisitList: true, sequence: 1, duration: 0);
        $undo = $this->endpoint()->respond(self::undo(['duration' => '2678400']));

        $this->assertSame(['saved' => true], self::json((string) $undo->getContent()));
        $this->assertSame(['offList 60 2026-03-09 09:30 7>2026-03-09 09:30 7 2678400s'], $this->store->moves);
    }

    public function testUndoWhoseEndCannotBeStoredIsRefused(): void
    {
        // From 09:30, the longest an appointment can be ends at 838:59:59.
        $this->store = FakeRescheduleStore::single(onVisitList: true, sequence: 1, duration: 0);
        $response = $this->endpoint()->respond(self::undo(['duration' => '2986200']));

        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => 'not_changeable'], self::json((string) $response->getContent()));
        $this->assertSame([], $this->store->moves);
    }

    public function testUndoIsRefusedWhenTheListPatientWasGivenALengthSince(): void
    {
        // The list saved no length; someone has since saved 30 minutes.
        $this->store = FakeRescheduleStore::single(onVisitList: true, sequence: 2, duration: 1800);
        $response = $this->endpoint()->respond(self::undo(['duration' => '3600']));

        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => 'changed'], self::json((string) $response->getContent()));
        $this->assertSame([], $this->store->moves);
    }

    /**
     * The Undo of a timed appointment's drop on a Visit List, as the calendar sends it.
     *
     * @param array<string, string> $body
     */
    private static function undo(array $body): Request
    {
        return self::post($body + [
            'csrf_token_form' => 'good-token', 'pc_move' => '1', 'eid' => '60', 'anyway' => '1',
            'from' => '2026-03-09', 'from_time' => '', 'from_provider' => '7', 'from_duration' => '0',
            'to' => '2026-03-09', 'time' => '09:30', 'provider' => '7', 'position' => '',
        ]);
    }

    public function testUndoOfALongAppointmentPastTheScheduleIsRefusedWithAReasonForAUserWhoMayNotOverride(): void
    {
        // A 25-hour appointment given back its length runs past the provider's day. Undo sends
        // anyway=1, but a user who may not save despite a warning is told why, and the patient
        // stays on the list, as any move of that appointment would.
        $this->mayOverride = false;
        $this->schedule = new FakeScheduleCheck(ScheduleWarning::ProviderUnavailable);
        $this->store = FakeRescheduleStore::single(onVisitList: true, sequence: 2);
        $response = $this->endpoint()->respond(self::post([
            'csrf_token_form' => 'good-token', 'pc_move' => '1', 'eid' => '60', 'anyway' => '1',
            'from' => '2026-03-09', 'from_time' => '', 'from_provider' => '7',
            'to' => '2026-03-09', 'time' => '09:30', 'provider' => '7', 'position' => '', 'duration' => '90000',
        ]));

        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => 'provider_unavailable_choose'], self::json((string) $response->getContent()));
        $this->assertSame([], $this->store->moves);
    }

    public function testADragOrAMoveWithCheckIsOnlyChecked(): void
    {
        $drag = $this->endpoint()->respond(self::post([
            'csrf_token_form' => 'good-token', 'pc_move' => '1', 'eid' => '60', 'check' => '1',
            'from' => '2026-03-09', 'from_time' => '09:30', 'from_provider' => '7',
            'to' => '2026-03-10', 'time' => '11:15', 'provider' => '8', 'position' => '',
        ]));
        $move = $this->endpoint()->respond(self::post([
            'csrf_token_form' => 'good-token', 'eid' => '60', 'from' => '2026-03-09', 'to' => '2026-03-16', 'check' => '1',
        ]));

        $this->assertSame(Response::HTTP_OK, $drag->getStatusCode());
        $this->assertSame(['saved' => false, 'allowed' => true], self::json((string) $drag->getContent()));
        $this->assertSame(['saved' => false, 'allowed' => true], self::json((string) $move->getContent()));
        $this->assertSame([], $this->store->moves);
    }

    public function testACheckGetsTheWarningASaveWould(): void
    {
        $this->schedule = new FakeScheduleCheck(ScheduleWarning::Holiday);

        $response = $this->endpoint()->respond(self::post([
            'csrf_token_form' => 'good-token', 'eid' => '60', 'from' => '2026-03-09', 'to' => '2026-03-16', 'check' => '1',
        ]));

        $this->assertSame(['saved' => false, 'reason' => 'holiday', 'confirm' => true], self::json((string) $response->getContent()));
        $this->assertSame([], $this->store->moves);
    }

    public function testADropAfterTheLastPatientPostsLast(): void
    {
        $this->store->listStarts['7 2026-03-09 08:00'] = '08:00';

        $response = $this->endpoint()->respond(self::post([
            'csrf_token_form' => 'good-token', 'pc_move' => '1', 'eid' => '60',
            'from' => '2026-03-09', 'from_time' => '09:30', 'from_provider' => '7',
            'to' => '2026-03-09', 'time' => '08:00', 'provider' => '7', 'position' => 'last',
        ]));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['list 60 2026-03-09 09:30 7>2026-03-09 08:00 7 #' . PHP_INT_MAX], $this->store->moves);
    }

    public function testADropOnAVisitListPostsItsPlace(): void
    {
        $this->store->listStarts['7 2026-03-09 08:00'] = '08:00';

        $response = $this->endpoint()->respond(self::post([
            'csrf_token_form' => 'good-token', 'pc_move' => '1', 'eid' => '60',
            'from' => '2026-03-09', 'from_time' => '09:30', 'from_provider' => '7',
            'to' => '2026-03-09', 'time' => '08:00', 'provider' => '7', 'position' => '3',
        ]));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['list 60 2026-03-09 09:30 7>2026-03-09 08:00 7 #3'], $this->store->moves);
    }

    public function testUndoOfADropOnAVisitListGivesBackTheLengthItHad(): void
    {
        // The drop: a 60-minute appointment put on the 08:00 list.
        $this->store->listStarts['7 2026-03-09 08:00'] = '08:00';
        $this->endpoint()->respond(self::post([
            'csrf_token_form' => 'good-token', 'pc_move' => '1', 'eid' => '60',
            'from' => '2026-03-09', 'from_time' => '09:30', 'from_provider' => '7',
            'to' => '2026-03-09', 'time' => '08:00', 'provider' => '7', 'position' => '2',
        ]));
        $this->assertSame(['list 60 2026-03-09 09:30 7>2026-03-09 08:00 7 #2'], $this->store->moves);
        // Its Undo, sent for it now that it is on the list (from_time '', no length), with the
        // length it had.
        $this->store = FakeRescheduleStore::single(onVisitList: true, sequence: 2, duration: 0);
        $response = $this->endpoint()->respond(self::undo(['duration' => '3600']));

        $this->assertSame(['saved' => true], self::json((string) $response->getContent()));
        $this->assertSame(['offList 60 2026-03-09 09:30 7>2026-03-09 09:30 7 3600s'], $this->store->moves);
    }

    public function testADragOfAnAppointmentWhoseLengthChangedSinceItWasShownIsAConflict(): void
    {
        $response = $this->endpoint()->respond(self::post([
            'csrf_token_form' => 'good-token', 'pc_move' => '1', 'eid' => '60',
            'from' => '2026-03-09', 'from_time' => '09:30', 'from_provider' => '7', 'from_duration' => '3600',
            'to' => '2026-03-09', 'time' => '08:00', 'provider' => '7', 'position' => '',
        ]));

        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => 'changed'], self::json((string) $response->getContent()));
        $this->assertSame([], $this->store->moves);
    }

    public function testAVisitListPatientDraggedToTheGridWithNoLengthGetsItsCategorysLength(): void
    {
        $this->store = FakeRescheduleStore::single(onVisitList: true, sequence: 2);

        $response = $this->endpoint()->respond(self::post([
            'csrf_token_form' => 'good-token', 'pc_move' => '1', 'eid' => '60',
            'from' => '2026-03-09', 'from_time' => '', 'from_provider' => '7',
            'to' => '2026-03-09', 'time' => '14:00', 'provider' => '7', 'position' => '',
        ]));

        $this->assertSame(['saved' => true], self::json((string) $response->getContent()));
        $this->assertSame(['offList 60 2026-03-09 09:30 7>2026-03-09 14:00 7 1800s'], $this->store->moves);
    }

    /**
     * @return array<string, array{array<string, mixed>, int, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedDragProvider(): array
    {
        $good = [
            'csrf_token_form' => 'good-token', 'pc_move' => '1', 'eid' => '60',
            'from' => '2026-03-09', 'from_time' => '09:30', 'from_provider' => '7',
            'to' => '2026-03-10', 'time' => '11:15', 'provider' => '8', 'position' => '',
        ];
        return [
            'no token' => [['csrf_token_form' => 'bad'] + $good, 403, 'csrf'],
            'no time' => [['time' => ''] + $good, 400, 'request'],
            'a time that is not real' => [['time' => '24:00'] + $good, 400, 'request'],
            'a time with seconds' => [['time' => '11:15:00'] + $good, 400, 'request'],
            'no provider' => [['provider' => null] + $good, 400, 'request'],
            'provider 0' => [['provider' => '0'] + $good, 400, 'request'],
            'no shown provider' => [['from_provider' => null] + $good, 400, 'request'],
            'no shown time' => [['from_time' => null] + $good, 400, 'request'],
            'no place' => [['position' => null] + $good, 400, 'request'],
            'place 0' => [['position' => '0'] + $good, 400, 'request'],
            'a place that is a word' => [['position' => 'first'] + $good, 400, 'request'],
            'a length of 0' => [['duration' => '0'] + $good, 400, 'request'],
            'a length that is no number' => [['duration' => '1h'] + $good, 400, 'request'],
            'a length no end can have' => [['duration' => '3020400'] + $good, 400, 'request'],
            'a length too big for an integer' => [['duration' => '9223372036854775808'] + $good, 400, 'request'],
            'a shown length too big for an integer' => [['from_duration' => '9223372036854775808'] + $good, 400, 'request'],
            'a shown length that is no number' => [['from_duration' => '-1'] + $good, 400, 'request'],
            'a date that is not real' => [['to' => '2026-02-30'] + $good, 400, 'request'],
            'moved since' => [['from_time' => '09:00'] + $good, 409, 'changed'],
            'no list there' => [['position' => '1'] + $good, 409, 'no_list'],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('refusedDragProvider')]
    public function testARefusedDrag(array $body, int $status, string $reason): void
    {
        $response = $this->endpoint()->respond(self::post(array_filter($body, static fn(mixed $value): bool => $value !== null)));

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => $reason], self::json((string) $response->getContent()));
        $this->assertSame([], $this->store->moves);
    }

    /**
     * @return array<string, array{array<string, string>, bool, bool, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function switchProvider(): array
    {
        // The hover box's Reschedule and a drag in the month view post the same move.
        $move = ['pc_reschedule' => '1', 'from' => '2026-03-09', 'to' => '2026-03-16'];
        $change = ['pc_change' => '1', 'field' => 'followup', 'expect' => '4 wks', 'value' => '6 wks'];
        $options = ['pc_change' => '1', 'field' => 'followup', 'options' => '1'];
        $drag = [
            'pc_move' => '1', 'from' => '2026-03-09', 'from_time' => '09:30', 'from_provider' => '7',
            'to' => '2026-03-10', 'time' => '11:15', 'provider' => '7', 'position' => '',
        ];
        return [
            'a move, both off' => [$move, false, false, false],
            'a move, only the hover box on' => [$move, true, false, true],
            'a move, only drag and drop on' => [$move, false, true, true],
            'a line change, both off' => [$change, false, false, false],
            'a line change, only the hover box on' => [$change, true, false, true],
            'a line change, only drag and drop on' => [$change, false, true, false],
            "a line's choices, only drag and drop on" => [$options, false, true, false],
            'a drag, both off' => [$drag, false, false, false],
            'a drag, only the hover box on' => [$drag, true, false, false],
            'a drag, only drag and drop on' => [$drag, false, true, true],
        ];
    }

    /**
     * @param array<string, string> $body
     */
    #[DataProvider('switchProvider')]
    public function testWhatTheSiteTurnedOffIsRefused(array $body, bool $hoverBoxOn, bool $dragDropOn, bool $allowed): void
    {
        $request = Request::create(
            '/interface/main/calendar/index.php',
            'POST',
            $body + ['csrf_token_form' => 'good-token', 'eid' => '60']
        );
        $response = $this->endpoint(hoverBoxOn: $hoverBoxOn, dragDropOn: $dragDropOn)->respond($request);
        $answer = self::json((string) $response->getContent());

        if ($allowed) {
            $this->assertSame(['saved' => true], $answer);
            $this->assertCount(1, $this->store->moves);
            return;
        }
        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => 'turned_off'], $answer);
        $this->assertSame([], $this->store->moves);
    }

    public function testOnlyAPostIsAnswered(): void
    {
        $response = $this->endpoint()->respond(Request::create('/interface/main/calendar/index.php', 'GET', ['pc_reschedule' => '1']));

        $this->assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $response->getStatusCode());
    }

    public function testALineChangeOnTheDateTheBoxShowedIsSaved(): void
    {
        $response = $this->endpoint()->respond(self::postChange(['field' => 'status', 'expect' => '-', 'value' => '@', 'from' => '2026-03-09']));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['status 60 ->@'], $this->store->moves);
    }

    public function testALineChangeFromABoxShowingTheOldDateIsAConflict(): void
    {
        $response = $this->endpoint()->respond(self::postChange(['field' => 'status', 'expect' => '-', 'value' => '@', 'from' => '2026-03-02']));

        $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => 'changed'], self::json((string) $response->getContent()));
        $this->assertSame([], $this->store->moves);
    }

    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function malformedShownDateProvider(): array
    {
        return [
            'empty' => [''],
            'not a real date' => ['2026-02-30'],
            'another format' => ['03/09/2026'],
            'Ymd' => ['20260309'],
            'a list' => [['2026-03-09']],
        ];
    }

    #[DataProvider('malformedShownDateProvider')]
    public function testAMalformedShownDateIsABadRequest(mixed $from): void
    {
        $response = $this->endpoint()->respond(self::postChange(['field' => 'status', 'expect' => '-', 'value' => '@', 'from' => $from]));

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => 'request'], self::json((string) $response->getContent()));
        $this->assertSame([], $this->store->moves);
    }
}
