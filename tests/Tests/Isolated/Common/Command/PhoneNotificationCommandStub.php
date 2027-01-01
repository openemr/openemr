<?php

/**
 * Stub that replaces every external side effect with a fixture.
 *
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Command;

use OpenEMR\Common\Command\PhoneNotificationCommand;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Reminder\Maviq\MaviqClient;

/**
 * Stub that replaces every external side effect with a fixture.
 */
class PhoneNotificationCommandStub extends PhoneNotificationCommand
{
    /** @var list<array{type: string, pid: string, pc_eid: string}> */
    public array $markedSent = [];

    /** @var list<array{row: array<string, mixed>, message: string, gateway: string}> */
    public array $insertedLogs = [];

    /** @var list<string> */
    public array $logEntries = [];

    public int $lastTriggerHours = 0;

    /**
     * @param list<array<string, mixed>> $patients
     * @param array{phone_map: array<int, string>, msg_map: array<int, string>} $facilitiesMap
     * @param array<string, mixed> $globalsOverrides
     */
    public function __construct(
        private readonly array $patients = [],
        private readonly array $facilitiesMap = ['phone_map' => [], 'msg_map' => []],
        private readonly string $decryptedPassword = 'decrypted',
        private readonly ?FakeMaviqClient $client = null,
        array $globalsOverrides = [],
    ) {
        parent::__construct();
        $this->setGlobalsBag(new OEGlobalsBag(array_replace([
            'phone_gateway_url' => 'https://example.test',
            'phone_gateway_username' => 'user',
            'phone_gateway_password' => 'encrypted-blob',
            'phone_notification_hour' => 72,
            'phone_time_range' => '9-17',
            'phone_appt_message' => ['Default' => 'default hello'],
            'phone_reminder_log_dir' => '',
        ], $globalsOverrides)));
    }

    protected function loadHelpers(): void
    {
        // Skip legacy helper loading in tests.
    }

    protected function decryptPassword(string $encrypted): string
    {
        return $this->decryptedPassword;
    }

    protected function fetchFacilitiesMap(): array
    {
        return $this->facilitiesMap;
    }

    protected function fetchPendingPatients(string $type, int $triggerHours): array
    {
        $this->lastTriggerHours = $triggerHours;
        return $this->patients;
    }

    protected function createMaviqClient(string $id, string $token, string $url): MaviqClient
    {
        $client = $this->client ?? new FakeMaviqClient([]);
        $client->siteId = $id;
        $client->token = $token;
        $client->endpoint = $url;
        return $client;
    }

    protected function markReminderSent(string $type, string $pid, string $pcEid): void
    {
        $this->markedSent[] = ['type' => $type, 'pid' => $pid, 'pc_eid' => $pcEid];
    }

    protected function insertLogEntry(array $row, string $phoneMsg, string $phoneGateway): void
    {
        $this->insertedLogs[] = ['row' => $row, 'message' => $phoneMsg, 'gateway' => $phoneGateway];
    }

    protected function writeLog(?string $path, string $data): void
    {
        $this->logEntries[] = $data;
    }
}
