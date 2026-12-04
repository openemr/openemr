<?php

/**
 * ChangeOption
 *
 * One choice for a line of the hover box: the value posted, the label in the list, and the
 * text the box's line shows once it is chosen.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

final readonly class ChangeOption
{
    public function __construct(
        public string $value,
        public string $label,
        public string $text,
    ) {
    }
}
