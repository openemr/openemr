<?php

/**
 * ArrivalStatuses
 *
 * Which appointment statuses (list_options, list apptstat) mean the patient has arrived
 * (toggle_setting_1), has left (toggle_setting_2), or won't be seen (canceled, canceled
 * under 24 hours, no show). ArrivalAppointmentPicker uses them to choose which of a patient's
 * appointments today a payment checks in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Arrival;

use OpenEMR\Common\Database\QueryUtils;

final readonly class ArrivalStatuses
{
    /**
     * Canceled, canceled under 24 hours, and no show. The status list has no setting for these,
     * so they are the codes OpenEMR ships with.
     */
    public const NOT_SEEN = ['x', '%', '?'];

    /**
     * @param list<string> $arrived status codes that check a patient in
     * @param list<string> $left status codes that check a patient out
     */
    public function __construct(
        private array $arrived,
        private array $left,
    ) {
    }

    public static function fromDatabase(): self
    {
        $arrived = [];
        $left = [];
        $rows = QueryUtils::fetchRecords(
            "SELECT option_id, toggle_setting_1, toggle_setting_2 FROM list_options " .
            "WHERE list_id = 'apptstat' AND activity = 1"
        );
        foreach ($rows as $row) {
            $code = $row['option_id'] ?? null;
            if (!is_string($code)) {
                continue;
            }
            if (self::isOn($row['toggle_setting_1'] ?? null)) {
                $arrived[] = $code;
            }
            if (self::isOn($row['toggle_setting_2'] ?? null)) {
                $left[] = $code;
            }
        }
        return new self($arrived, $left);
    }

    /** Canceled, a no show, or already checked out: not an appointment to check in. */
    public function isOver(string $status): bool
    {
        return in_array($status, self::NOT_SEEN, true) || in_array($status, $this->left, true);
    }

    public function isArrived(string $status): bool
    {
        return in_array($status, $this->arrived, true);
    }

    private static function isOn(mixed $setting): bool
    {
        return $setting === 1 || $setting === '1';
    }
}
