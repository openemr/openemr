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

use OpenEMR\Appointment\Reschedule\AppointmentChange;
use OpenEMR\Appointment\Reschedule\AppointmentReschedule;
use OpenEMR\Appointment\Reschedule\RescheduleEndpoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
final class RescheduleEndpointTest extends TestCase
{
    private FakeRescheduleStore $store;

    protected function setUp(): void
    {
        $this->store = FakeRescheduleStore::single();
    }

    private function endpoint(): RescheduleEndpoint
    {
        return new RescheduleEndpoint(
            new AppointmentReschedule($this->store),
            new AppointmentChange($this->store, new FakeChangeChoices()),
            static fn(string $token): bool => $token === 'good-token'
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

        $this->assertSame(200, $response->getStatusCode());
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

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('repeating', self::json((string) $response->getContent())['reason'] ?? null);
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

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['saved' => true], self::json((string) $response->getContent()));
        $this->assertSame(['provider 60 7>8'], $this->store->moves);
    }

    public function testAStatusChangeIsSaved(): void
    {
        $response = $this->endpoint()->respond(self::postChange(['field' => 'status', 'expect' => '-', 'value' => '@']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['status 60 ->@'], $this->store->moves);
    }

    public function testACommentCanBeCleared(): void
    {
        $response = $this->endpoint()->respond(self::postChange(['field' => 'comment', 'expect' => 'Call first', 'value' => '']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['comment 60 Call first>'], $this->store->moves);
    }

    public function testATooLongCommentIsRefused(): void
    {
        $response = $this->endpoint()->respond(self::postChange(['field' => 'comment', 'expect' => 'Call first', 'value' => str_repeat('a', 1001)]));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['saved' => false, 'reason' => 'too_long'], self::json((string) $response->getContent()));
    }

    public function testTheChoicesForALine(): void
    {
        $response = $this->endpoint()->respond(self::postChange(['field' => 'facility', 'options' => '1']));

        $this->assertSame(200, $response->getStatusCode());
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

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('not_changeable', self::json((string) $response->getContent())['reason'] ?? null);
    }

    public function testOnlyAPostIsAnswered(): void
    {
        $response = $this->endpoint()->respond(Request::create('/interface/main/calendar/index.php', 'GET', ['pc_reschedule' => '1']));

        $this->assertSame(405, $response->getStatusCode());
    }
}
