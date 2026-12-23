<?php

/**
 * An audit account that already exists does not get a new password.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging\Audit;

use OpenEMR\Common\Logging\Audit\AuditLogGrantPlan;
use PHPUnit\Framework\TestCase;

final class AuditAccountStatementTest extends TestCase
{
    public function testAnExistingAccountIsNotGivenAPassword(): void
    {
        $plan = new AuditLogGrantPlan('openemr', 'app', 'localhost', 'oe_audit_abc', 'localhost');
        $statements = $plan->statementsForExistingAccount();
        $this->assertNotSame([], $statements);
        foreach ($statements as $statement) {
            $this->assertStringNotContainsString('IDENTIFIED BY', $statement);
            $this->assertStringNotContainsString('ALTER USER', $statement);
        }
        $this->assertStringContainsString('CREATE USER IF NOT EXISTS', $statements[0]);
    }
}
