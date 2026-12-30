<?php

/**
 * Email client stand-in for the appointment notification runner tests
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

use OpenEMR\Modules\FaxSMS\Controller\EmailClient;

class FakeEmailClient extends EmailClient
{
    public bool $emailIsValid = true;
    public ?\Throwable $emailReminderThrows = null;
    public int $emailReminderCalls = 0;

    public function __construct()
    {
        // Skip parent::__construct() — module-enable check + crypto setup are not needed.
    }

    public function validEmail(mixed $email): bool
    {
        return $this->emailIsValid;
    }

    public function emailReminder(mixed $email, mixed $body): void
    {
        $this->emailReminderCalls++;
        if ($this->emailReminderThrows !== null) {
            throw $this->emailReminderThrows;
        }
    }
}
