<?php

/**
 * Isolated tests verifying portal appointment cancellation bypasses booking-only
 * slot and default-duration validation while keeping ownership checks intact.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Portal;

use PHPUnit\Framework\TestCase;

final class PortalAppointmentCancelTest extends TestCase
{
    public function testPortalCancelActionSkipsBookingValidationAndUpdatesByCalendarPid(): void
    {
        $source = file_get_contents(__DIR__ . '/../../../../portal/add_edit_event_user.php');
        $this->assertIsString($source);

        // Patient ownership check remains unconditional before booking validation skip.
        $this->assertStringContainsString("if (\$_POST['form_pid'] != \$pid)", $source);
        $this->assertStringContainsString("\$skipBookingValidation = \$eid !== 0 && \$form_action === 'cancel';", $source);

        // Dedicated cancel branch updates only status, comments, and timestamp scoped by calendarPid.
        $this->assertStringContainsString('} elseif ($form_action === "cancel" && $eid !== 0) {', $source);
        $this->assertStringContainsString(
            "SET pc_apptstatus = 'x', pc_hometext = ?, pc_time = NOW() WHERE pc_eid = ? AND pc_pid = ?",
            $source
        );
        $this->assertStringContainsString('[$cancelComments, $eid, $calendarPid]', $source);

        // Frontend cancel_appointment() submits form_action="cancel" directly instead of validate() -> "save".
        $this->assertStringContainsString("document.getElementById('form_action').value = \"cancel\";", $source);
    }
}
