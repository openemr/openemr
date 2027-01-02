<?php

/**
 * Isolated tests for Flow Board status time alert predicate.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Appointment\FlowBoard;

use OpenEMR\Appointment\FlowBoard\StatusTimeAlert;
use PHPUnit\Framework\TestCase;

final class StatusTimeAlertTest extends TestCase
{
    public function testAlertsWhenActiveArrivedStatusMeetsOrExceedsThreshold(): void
    {
        $this->assertTrue(StatusTimeAlert::isOverLimit(true, true, 15, 15));
        $this->assertTrue(StatusTimeAlert::isOverLimit(true, true, 22.0, 15));
    }

    public function testDoesNotAlertBelowThresholdOrWhenDisabled(): void
    {
        $this->assertFalse(StatusTimeAlert::isOverLimit(true, true, 14, 15));
        $this->assertFalse(StatusTimeAlert::isOverLimit(true, true, 30, 0));
        $this->assertFalse(StatusTimeAlert::isOverLimit(true, true, 30, -5));
    }

    public function testDoesNotAlertWhenUnarrivedOrCheckedOut(): void
    {
        $this->assertFalse(StatusTimeAlert::isOverLimit(false, true, 45, 10));
        $this->assertFalse(StatusTimeAlert::isOverLimit(true, false, 45, 10));
    }
}
