<?php

/**
 * Tests turning EHI import on and off, its end date, and its audit log entries.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\EhiExporter\Import;

use Lcobucci\Clock\FrozenClock;
use OpenEMR\Modules\EhiExporter\Import\Access\ImportSwitch;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportException;
use OpenEMR\Tests\Isolated\Modules\EhiExporter\Import\Fakes\InMemoryImportSwitchStore;
use OpenEMR\Tests\Isolated\Modules\EhiExporter\Import\Fakes\RecordingImportAuditLog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class ImportSwitchTest extends TestCase
{
    private InMemoryImportSwitchStore $store;
    private RecordingImportAuditLog $audit;
    private FrozenClock $clock;
    private ImportSwitch $switch;

    public static function setUpBeforeClass(): void
    {
        ModuleAutoloader::register();
    }

    protected function setUp(): void
    {
        $this->store = new InMemoryImportSwitchStore();
        $this->audit = new RecordingImportAuditLog();
        $this->clock = new FrozenClock(new \DateTimeImmutable('2026-12-07 10:00:00'));
        $this->switch = new ImportSwitch($this->store, $this->clock, $this->audit);
    }

    public function testImportIsOffUntilTurnedOn(): void
    {
        self::assertNull($this->switch->openWindow('admin'));
        self::assertSame([], $this->audit->entries);
    }

    public function testRequireOpenExplainsHowToTurnImportOn(): void
    {
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('bin/console ehi:import-enable --user=<admin> --days=7');
        $this->switch->requireOpen('admin');
    }

    public function testEnableOpensImportForTheGivenDaysAndLogsIt(): void
    {
        $window = $this->switch->enable('admin', 1, 7);

        self::assertEquals(new \DateTimeImmutable('2026-12-14 10:00:00'), $window->enabledUntil);
        self::assertSame(1, $window->enabledBy);
        self::assertSame($window, $this->switch->requireOpen('admin'));
        self::assertSame([['admin', 'EHI import turned on until 2026-12-14 10:00']], $this->audit->entries);
    }

    /**
     * @return array<string, array{int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function outOfRangeDays(): array
    {
        return [
            'zero days' => [0],
            'more than 30 days' => [31],
        ];
    }

    #[DataProvider('outOfRangeDays')]
    public function testEnableRefusesDaysOutsideOneToThirty(int $days): void
    {
        try {
            $this->switch->enable('admin', 1, $days);
            self::fail('Expected the days to be refused');
        } catch (ImportException $e) {
            self::assertSame('Import can be turned on for 1 to 30 days', $e->getMessage());
        }
        self::assertNull($this->store->window);
        self::assertSame([], $this->audit->entries);
    }

    public function testEnablingAgainReplacesTheEndDate(): void
    {
        $this->switch->enable('admin', 1, 7);
        $this->switch->enable('admin', 1, 1);

        self::assertEquals(new \DateTimeImmutable('2026-12-08 10:00:00'), $this->switch->requireOpen('admin')->enabledUntil);
    }

    public function testImportTurnsItselfOffWhenTheEndDatePassesAndLogsItOnce(): void
    {
        $this->switch->enable('admin', 1, 1);

        $this->clock->setTo(new \DateTimeImmutable('2026-12-08 09:59:59'));
        self::assertNotNull($this->switch->openWindow('admin'));

        $this->clock->setTo(new \DateTimeImmutable('2026-12-08 10:00:00'));
        self::assertNull($this->switch->openWindow('clerk'));
        self::assertNull($this->switch->openWindow('clerk'));

        self::assertNull($this->store->window);
        self::assertSame(
            [
                ['admin', 'EHI import turned on until 2026-12-08 10:00'],
                ['clerk', 'EHI import turned off: its end date 2026-12-08 10:00 passed'],
            ],
            $this->audit->entries
        );
    }

    public function testDisableTurnsImportOffAndLogsIt(): void
    {
        $this->switch->enable('admin', 1, 7);

        self::assertTrue($this->switch->disable('admin'));
        self::assertNull($this->store->window);
        self::assertSame(['admin', 'EHI import turned off'], $this->audit->entries[1]);
    }

    public function testDisableWhenAlreadyOffChangesNothing(): void
    {
        self::assertFalse($this->switch->disable('admin'));
        self::assertSame([], $this->audit->entries);
    }
}
