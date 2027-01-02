<?php

/**
 * Isolated unit tests for PhiAccessDisclosureService.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging;

use OpenEMR\Common\Logging\PhiAccessDisclosureService;
use PHPUnit\Framework\TestCase;

final class PhiAccessDisclosureServiceTest extends TestCase
{
    public function testDateOnlyCorrectionAffectingZeroRowsReturnsFalse(): void
    {
        $service = new PhiAccessDisclosureService(
            queryRow: static fn (string $sql, array $binds): array => [
                'date' => '2026-12-01 09:00:00',
                'event' => 'phi-disclosure',
                'recipient' => 'Clinic A',
                'description' => 'Referral',
            ],
            executeWrite: static fn (string $sql, array $binds): int => 0,
        );

        $this->assertFalse($service->update(
            '2026-12-02 10:00:00',
            'phi-disclosure',
            'Clinic A',
            'Referral',
            10,
            42,
        ));
    }

    public function testIdenticalValuesIncludingDateAffectingZeroRowsReturnsTrue(): void
    {
        $service = new PhiAccessDisclosureService(
            queryRow: static fn (string $sql, array $binds): array => [
                'date' => '2026-12-01 09:00:00',
                'event' => 'phi-disclosure',
                'recipient' => 'Clinic A',
                'description' => 'Referral',
            ],
            executeWrite: static fn (string $sql, array $binds): int => 0,
        );

        $this->assertTrue($service->update(
            '2026-12-01 09:00:00',
            'phi-disclosure',
            'Clinic A',
            'Referral',
            10,
            42,
        ));
    }

    public function testEquivalentDateFormsAffectingZeroRowsReturnTrue(): void
    {
        $service = new PhiAccessDisclosureService(
            queryRow: static fn (string $sql, array $binds): array => [
                'date' => '2026-12-01 09:00:00',
                'event' => 'phi-disclosure',
                'recipient' => 'Clinic A',
                'description' => 'Referral',
            ],
            executeWrite: static fn (string $sql, array $binds): int => 0,
        );

        foreach (['2026-12-01T09:00', '2026-12-1 9:00', '2026-12-01T9:0:0'] as $date) {
            $this->assertTrue($service->update($date, 'phi-disclosure', 'Clinic A', 'Referral', 10, 42), $date);
        }
        $this->assertFalse($service->update('2026-12-1 9:01', 'phi-disclosure', 'Clinic A', 'Referral', 10, 42));
    }

    public function testUpdateAndDeleteRejectNonPositivePatientId(): void
    {
        $service = new PhiAccessDisclosureService(
            queryRow: static fn (string $sql, array $binds): false => false,
            executeWrite: static fn (string $sql, array $binds): int => 1,
        );

        $this->assertFalse($service->update('2026-12-01', 'ev', 'Rec', 'Desc', 10, 0));
        $this->assertFalse($service->update('2026-12-01', 'ev', 'Rec', 'Desc', 10, -5));
        $this->assertFalse($service->delete(10, 0));
        $this->assertFalse($service->delete(10, ''));
    }

    public function testRecipientLongerThan255CharactersIsRejected(): void
    {
        $service = new PhiAccessDisclosureService(
            queryRow: static fn (string $sql, array $binds): false => false,
            executeWrite: static fn (string $sql, array $binds): int => 0,
        );

        $this->expectException(\InvalidArgumentException::class);
        $service->update('2026-12-01', 'ev', str_repeat('a', 256), 'Desc', 10, 42);
    }

    public function testIdenticalValuesWithDateOmittedSecondsAffectingZeroRowsReturnsTrue(): void
    {
        $service = new PhiAccessDisclosureService(
            queryRow: static fn (string $sql, array $binds): array => [
                'date' => '2026-12-01 09:00:00',
                'event' => 'phi-disclosure',
                'recipient' => 'Clinic A',
                'description' => 'Referral',
            ],
            executeWrite: static fn (string $sql, array $binds): int => 0,
        );

        $this->assertTrue($service->update(
            '2026-12-01 09:00',
            'phi-disclosure',
            'Clinic A',
            'Referral',
            10,
            42,
        ));
    }

    public function testRecordUsesInjectedQueryRowForChartCheck(): void
    {
        $queried = [];
        $written = [];
        $service = new PhiAccessDisclosureService(
            queryRow: static function (string $sql, array $binds) use (&$queried): array {
                $queried[] = [$sql, $binds];
                return ['pid' => 42];
            },
            executeWrite: static function (string $sql, array $binds) use (&$written): int {
                $written[] = [$sql, $binds];
                return 1;
            },
        );

        $service->record('2025-01-01 12:00:00', 'disclosure', 42, 'Clinic', 'Notes', 'admin');

        $this->assertCount(1, $queried);
        $this->assertSame([42], $queried[0][1]);
        $this->assertCount(1, $written);
    }

    public function testFindUsesInjectedQueryRow(): void
    {
        $queried = [];
        $service = new PhiAccessDisclosureService(
            queryRow: static function (string $sql, array $binds) use (&$queried): array {
                $queried[] = [$sql, $binds];
                return [
                    'date' => '2025-01-01 12:00:00',
                    'recipient' => 'Clinic',
                    'description' => 'Notes',
                    'event' => 'disclosure',
                ];
            },
        );

        $row = $service->find(10, 42);

        $this->assertSame([10, 42], $queried[0][1]);
        $this->assertSame([
            'date' => '2025-01-01 12:00:00',
            'recipient' => 'Clinic',
            'description' => 'Notes',
            'event' => 'disclosure',
        ], $row);
    }
}
