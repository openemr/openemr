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
        $statements = [$plan->createAccountStatement('deadbeef'), ...$plan->grantStatements()];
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

    public function testApplicationGrantsDropUpdateAndDeleteOnTheAuditTables(): void
    {
        $statements = AuditLogGrantPlan::narrowApplicationStatements('openemr', 'app', 'localhost');
        $this->assertSame(
            "REVOKE ALL PRIVILEGES ON `openemr`.* FROM 'app'@'localhost'",
            $statements[0],
        );
        $this->assertStringNotContainsString('UPDATE', $statements[1]);
        $this->assertStringNotContainsString('DELETE', $statements[1]);
        $this->assertStringNotContainsString('DROP', $statements[1]);
        $this->assertDoesNotMatchRegularExpression('/\bALTER\b(?!\s+ROUTINE)/', $statements[1]);
        $this->assertDoesNotMatchRegularExpression('/\bINDEX\b/', $statements[1]);
        $this->assertStringNotContainsString('TRIGGER', $statements[1]);
        $tables = AuditLogGrantPlan::tablePrivilegeStatements(
            'openemr',
            'app',
            'localhost',
            ['log', 'users', 'api_log', 'log_comment_encrypt', 'log_chain_anchor', 'log_chain_link', 'log_chain_epoch'],
        );
        $this->assertSame(
            ["GRANT UPDATE, DELETE, DROP, ALTER, TRIGGER, INDEX ON `openemr`.`users` TO 'app'@'localhost'"],
            $tables,
        );
        // A table whose name needs quoting keeps its grants.
        $this->assertSame(
            [
                "GRANT UPDATE, DELETE, DROP, ALTER, TRIGGER, INDEX ON `openemr`.`module-data` TO 'app'@'localhost'",
                "GRANT UPDATE, DELETE, DROP, ALTER, TRIGGER, INDEX ON `openemr`.`odd``name` TO 'app'@'localhost'",
            ],
            AuditLogGrantPlan::tablePrivilegeStatements('openemr', 'app', 'localhost', ['module-data', 'odd`name', 'log']),
        );
    }

    public function testAuditGrantsGateLogChainAnchorOnTablePresence(): void
    {
        $plan = new AuditLogGrantPlan('openemr', 'app', 'localhost', 'oe_audit_abc', 'localhost');
        $withoutAnchor = $plan->grantStatements();
        $withAllChainTables = $plan->grantStatements(true, true, true);

        $this->assertContains("GRANT SELECT, INSERT ON `openemr`.`log_comment_encrypt` TO 'oe_audit_abc'@'localhost'", $withoutAnchor);
        $this->assertNotContains("GRANT SELECT, INSERT, UPDATE ON `openemr`.`log_chain_anchor` TO 'oe_audit_abc'@'localhost'", $withoutAnchor);
        $this->assertNotContains("GRANT SELECT, INSERT ON `openemr`.`log_chain_link` TO 'oe_audit_abc'@'localhost'", $withoutAnchor);
        $this->assertNotContains("GRANT SELECT ON `openemr`.`log_chain_epoch` TO 'oe_audit_abc'@'localhost'", $withoutAnchor);
        $this->assertContains("GRANT SELECT, INSERT, UPDATE ON `openemr`.`log_chain_anchor` TO 'oe_audit_abc'@'localhost'", $withAllChainTables);
        $this->assertContains("GRANT SELECT, INSERT ON `openemr`.`log_chain_link` TO 'oe_audit_abc'@'localhost'", $withAllChainTables);
        $this->assertContains("GRANT SELECT ON `openemr`.`log_chain_epoch` TO 'oe_audit_abc'@'localhost'", $withAllChainTables);
    }
}
