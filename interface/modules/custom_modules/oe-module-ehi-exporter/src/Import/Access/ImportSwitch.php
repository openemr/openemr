<?php

/**
 * Turns import on for a limited number of days and off again, and refuses imports while it is off. Every change is written to the audit log.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Access;

use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportException;
use Psr\Clock\ClockInterface;

final readonly class ImportSwitch
{
    public const DEFAULT_DAYS = 7;
    public const MAX_DAYS = 30;

    private const SHOWN_FORMAT = 'Y-m-d H:i';

    public function __construct(
        private ImportSwitchStore $store,
        private ClockInterface $clock,
        private ImportAuditLog $audit,
    ) {
    }

    /**
     * @throws ImportException when $days is outside 1 to MAX_DAYS
     */
    public function enable(string $username, int $userId, int $days): ImportWindow
    {
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new ImportException('Import can be turned on for 1 to ' . self::MAX_DAYS . ' days');
        }
        $now = $this->clock->now();
        $window = new ImportWindow($now, $now->modify('+' . $days . ' days'), $userId);
        $this->store->save($window);
        $this->audit->record($username, 'EHI import turned on until ' . $window->enabledUntil->format(self::SHOWN_FORMAT));
        return $window;
    }

    /**
     * @return bool false when import was already off
     */
    public function disable(string $username): bool
    {
        if ($this->openWindow($username) === null) {
            return false;
        }
        $this->store->clear();
        $this->audit->record($username, 'EHI import turned off');
        return true;
    }

    /**
     * The window import is open in, or null when import is off. A window whose end
     * date has passed is cleared and its expiry written to the audit log.
     */
    public function openWindow(string $username): ?ImportWindow
    {
        $window = $this->store->current();
        if ($window === null) {
            return null;
        }
        if ($window->isOpenAt($this->clock->now())) {
            return $window;
        }
        $this->store->clear();
        $this->audit->record(
            $username,
            'EHI import turned off: its end date ' . $window->enabledUntil->format(self::SHOWN_FORMAT) . ' passed'
        );
        return null;
    }

    /**
     * @throws ImportException when import is off
     */
    public function requireOpen(string $username): ImportWindow
    {
        return $this->openWindow($username) ?? throw new ImportException(
            'EHI import is turned off. An administrator can turn it on for up to ' . self::MAX_DAYS
            . ' days with: bin/console ehi:import-enable --user=<admin> --days=' . self::DEFAULT_DAYS
        );
    }

    public static function shown(\DateTimeImmutable $date): string
    {
        return $date->format(self::SHOWN_FORMAT);
    }
}
