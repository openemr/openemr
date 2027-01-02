<?php

/**
 * Isolated FlowBoardChangeEndpoint Test
 *
 * Reading the Flow Board dropdown's POST and answering with JSON.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\FlowBoard;

use DateTimeImmutable;
use Lcobucci\Clock\FrozenClock;
use OpenEMR\Appointment\FlowBoard\FlowBoardChange;
use OpenEMR\Appointment\FlowBoard\FlowBoardChangeEndpoint;
use OpenEMR\Appointment\FlowBoard\FlowBoardDetailChange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

final class FlowBoardChangeEndpointTest extends TestCase
{
    /**
     * @param array<string, string|list<string>> $body
     * @return array{int, mixed}
     */
    private static function respond(FakeFlowBoardStore $store, array $body, string $method = 'POST', bool $canChangeDetails = true): array
    {
        $endpoint = new FlowBoardChangeEndpoint(
            new FlowBoardChange($store, true, new FrozenClock(new DateTimeImmutable('2026-11-28 12:00:00'))),
            new FlowBoardDetailChange($store, new EventDispatcher()),
            $canChangeDetails
        );
        $response = $endpoint->respond(Request::create('/', $method, $body), 'admin');
        $content = $response->getContent();
        return [$response->getStatusCode(), json_decode(is_string($content) ? $content : '', true)];
    }

    public function testASavedChange(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'));

        $this->assertSame([200, ['saved' => true]], self::respond($store, ['eid' => '768', 'status' => '@', 'room' => '2']));
        $this->assertSame([['eventId' => 768, 'user' => 'admin', 'status' => '@', 'room' => '2', 'encounter' => 0]], $store->saved);
    }

    /**
     * @return array<string, array{array<string, string|list<string>>, string, int, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function failureProvider(): array
    {
        return [
            'not a POST' => [['eid' => '768', 'status' => '@'], 'GET', 405, 'method'],
            'no event' => [['status' => '@'], 'POST', 400, 'request'],
            'event not a number' => [['eid' => '7x', 'status' => '@'], 'POST', 400, 'request'],
            'nothing to change' => [['eid' => '768'], 'POST', 400, 'request'],
            'empty status' => [['eid' => '768', 'status' => ''], 'POST', 400, 'request'],
            'event as a list' => [['eid' => ['768'], 'status' => '@'], 'POST', 400, 'request'],
            'status as a list' => [['eid' => '768', 'status' => ['@']], 'POST', 400, 'request'],
            'room as a list' => [['eid' => '768', 'room' => ['1']], 'POST', 400, 'request'],
            'no such appointment' => [['eid' => '5', 'status' => '@'], 'POST', 404, 'not_found'],
            'unknown status' => [['eid' => '768', 'status' => 'zz'], 'POST', 400, 'status'],
            'unknown room' => [['eid' => '768', 'room' => '9'], 'POST', 400, 'room'],
            'visit type with a status' => [['eid' => '768', 'category' => '9', 'status' => '@'], 'POST', 400, 'request'],
            'provider with a room' => [['eid' => '768', 'provider' => '8', 'room' => '2'], 'POST', 400, 'request'],
            'visit type not a number' => [['eid' => '768', 'category' => '9x'], 'POST', 400, 'request'],
            'provider zero' => [['eid' => '768', 'provider' => '0'], 'POST', 400, 'request'],
            'provider as a list' => [['eid' => '768', 'provider' => ['8']], 'POST', 400, 'request'],
            'unknown visit type' => [['eid' => '768', 'category' => '99'], 'POST', 400, 'category'],
            'unknown provider' => [['eid' => '768', 'provider' => '99'], 'POST', 400, 'provider'],
            'visit type, no such appointment' => [['eid' => '5', 'category' => '9'], 'POST', 404, 'not_found'],
        ];
    }

    /**
     * @param array<string, string|list<string>> $body
     */
    #[DataProvider('failureProvider')]
    public function testFailures(array $body, string $method, int $status, string $reason): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'));

        $this->assertSame([$status, ['saved' => false, 'reason' => $reason]], self::respond($store, $body, $method));
        $this->assertSame([], $store->saved);
        $this->assertSame([], $store->savedDetails);
    }

    public function testASavedVisitTypeAndProvider(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'));

        $this->assertSame([200, ['saved' => true]], self::respond($store, ['eid' => '768', 'category' => '9', 'provider' => '8']));
        $this->assertSame([['eventId' => 768, 'categoryId' => 9, 'title' => 'Established Patient', 'providerId' => 8]], $store->savedDetails);
        $this->assertSame([], $store->saved);
    }

    public function testAVisitListProviderChangeIsAConflict(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30', visitList: true));

        $this->assertSame([409, ['saved' => false, 'reason' => 'visit_list']], self::respond($store, ['eid' => '768', 'provider' => '8']));
        $this->assertSame([409, ['saved' => false, 'reason' => 'repeating']], self::respond(
            new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30', repeating: true)),
            ['eid' => '768', 'category' => '9']
        ));
        $this->assertSame([409, ['saved' => false, 'reason' => 'provider_group']], self::respond(
            new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30', providerGroup: true)),
            ['eid' => '768', 'provider' => '8']
        ));
    }

    public function testARepeatingAppointmentIsAConflict(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30', repeating: true));

        $this->assertSame([409, ['saved' => false, 'reason' => 'repeating']], self::respond($store, ['eid' => '768', 'status' => '@']));
    }

    public function testViewOnlyAccessChangesStatusAndRoomButNotVisitTypeOrProvider(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'));

        $this->assertSame([200, ['saved' => true]], self::respond($store, ['eid' => '768', 'room' => '2'], canChangeDetails: false));
        $this->assertSame([403, ['saved' => false, 'reason' => 'access']], self::respond($store, ['eid' => '768', 'category' => '9'], canChangeDetails: false));
        $this->assertSame([403, ['saved' => false, 'reason' => 'access']], self::respond($store, ['eid' => '768', 'provider' => '8'], canChangeDetails: false));
        $this->assertSame([], $store->savedDetails);
    }

    public function testASaveTheTrackerRefusesIsAConflict(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'), refuseSave: true);

        $this->assertSame([409, ['saved' => false, 'reason' => 'refused']], self::respond($store, ['eid' => '768', 'room' => '2']));
    }

    public function testTheDateTheBoardShowedIsChecked(): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'));

        $this->assertSame([200, ['saved' => true]], self::respond($store, ['eid' => '768', 'status' => '@', 'date' => '20261130']));
        $this->assertSame([409, ['saved' => false, 'reason' => 'changed']], self::respond($store, ['eid' => '768', 'room' => '2', 'date' => '20261129']));
        $this->assertSame([200, ['saved' => true]], self::respond($store, ['eid' => '768', 'category' => '9', 'date' => '20261130']));
        $this->assertSame([409, ['saved' => false, 'reason' => 'changed']], self::respond($store, ['eid' => '768', 'provider' => '8', 'date' => '20261129']));
        $this->assertCount(1, $store->saved);
        $this->assertCount(1, $store->savedDetails);
    }

    /**
     * @return array<string, array{string|list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function malformedDateProvider(): array
    {
        return [
            'empty' => [''],
            'Y-m-d' => ['2026-11-30'],
            'not a real date' => ['20260231'],
            'not digits' => ['2026113x'],
            'a list' => [['20261130']],
        ];
    }

    /**
     * @param string|list<string> $date
     */
    #[DataProvider('malformedDateProvider')]
    public function testAMalformedDateIsABadRequest(string|array $date): void
    {
        $store = new FakeFlowBoardStore(FakeFlowBoardStore::appointmentOn('2026-11-30'));

        $this->assertSame([400, ['saved' => false, 'reason' => 'request']], self::respond($store, ['eid' => '768', 'status' => '@', 'date' => $date]));
        $this->assertSame([], $store->saved);
    }
}
