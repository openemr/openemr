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
    public function testAccountCreationIsExclusiveAndNeverAltersExistingPasswords(): void
    {
        $plan = new AuditLogGrantPlan('openemr', 'app', 'localhost', 'oe_audit_abc', 'localhost');
        $statements = $plan->accountStatements('deadbeef');
        $this->assertNotSame([], $statements);
        $this->assertSame(
            "CREATE USER 'oe_audit_abc'@'localhost' IDENTIFIED BY 'deadbeef'",
            $statements[0],
        );
        foreach ($statements as $statement) {
            $this->assertStringNotContainsString('IF NOT EXISTS', $statement);
            $this->assertStringNotContainsString('ALTER USER', $statement);
        }
        $this->assertSame("DROP USER 'oe_audit_abc'@'localhost'", $plan->dropAccountStatement());
    }

    public function testAccountCreationPreservesServerTransportRequirements(): void
    {
        $plan = new AuditLogGrantPlan('openemr', 'app', 'localhost', 'oe_audit_abc', 'localhost');
        $this->assertSame(
            "CREATE USER 'oe_audit_abc'@'localhost' IDENTIFIED BY 'deadbeef' REQUIRE SSL",
            $plan->createAccountStatement('deadbeef', 'REQUIRE SSL'),
        );
        $this->assertSame(
            "CREATE USER 'oe_audit_abc'@'localhost' IDENTIFIED BY 'deadbeef' REQUIRE X509",
            $plan->createAccountStatement('deadbeef', 'REQUIRE X509'),
        );
    }
}
