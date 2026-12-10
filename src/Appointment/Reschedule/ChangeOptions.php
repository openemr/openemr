<?php

/**
 * ChangeOptions
 *
 * The choices for a line of an appointment's hover box, or why the line can't be changed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

final readonly class ChangeOptions
{
    /**
     * @param list<ChangeOption> $options
     * @param string             $current the appointment's value now
     */
    private function __construct(
        public ?RescheduleResult $refusal,
        public array $options,
        public string $current,
    ) {
    }

    /**
     * @param list<ChangeOption> $options
     */
    public static function of(array $options, string $current): self
    {
        return new self(null, $options, $current);
    }

    public static function refused(RescheduleResult $refusal): self
    {
        return new self($refusal, [], '');
    }
}
