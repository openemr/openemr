<?php

/**
 * Subclass that returns a canned set of "pending appointments" instead
 *
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\FaxSMS\Notification;

use OpenEMR\Modules\FaxSMS\Notification\AppointmentNotificationRunner;

/**
 * Subclass that returns a canned set of "pending appointments" instead
 * of querying the database. `fetchPendingAppointments()` is `protected`
 * on the base runner specifically to support this.
 */
class TestableRunner extends AppointmentNotificationRunner
{
    /** @var list<array<mixed>> */
    public array $stubAppointments = [];

    protected function fetchPendingAppointments(): array
    {
        return $this->stubAppointments;
    }
}
