<?php

/**
 * An appointment's status on a schedule: its code from the apptstat list, the title shown for
 * it, and the color the calendar gives it ('' when it has none).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Schedule;

final readonly class ScheduleStatus
{
    public function __construct(
        public string $code,
        public string $title,
        public string $color,
    ) {
    }

    /**
     * @return array{code: string, title: string, color: string}
     */
    public function toArray(): array
    {
        return ['code' => $this->code, 'title' => $this->title, 'color' => $this->color];
    }
}
