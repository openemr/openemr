<?php

/**
 * The trigger plan matches an installed row exactly.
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
use OpenEMR\Common\Logging\Audit\AuditLogPrivilegeApplicator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AuditTriggerPlanTest extends TestCase
{
    /**
     * @return array<string, array{?array<string, string>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function planProvider(): array
    {
        $statement = AuditLogGrantPlan::triggerStatements()[0];
        $body = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The audit log cannot be changed.'";

        return [
            'absent' => [null, 'create'],
            'same row' => [[
                'EVENT_OBJECT_TABLE' => 'log',
                'EVENT_MANIPULATION' => 'UPDATE',
                'ACTION_TIMING' => 'BEFORE',
                'ACTION_STATEMENT' => $body,
            ], 'skip'],
            'extra statement in the body' => [[
                'EVENT_OBJECT_TABLE' => 'log',
                'EVENT_MANIPULATION' => 'UPDATE',
                'ACTION_TIMING' => 'BEFORE',
                'ACTION_STATEMENT' => "SET @x = 1; " . $body,
            ], 'fail'],
            'after timing' => [[
                'EVENT_OBJECT_TABLE' => 'log',
                'EVENT_MANIPULATION' => 'UPDATE',
                'ACTION_TIMING' => 'AFTER',
                'ACTION_STATEMENT' => $body,
            ], 'fail'],
            'other table' => [[
                'EVENT_OBJECT_TABLE' => 'patient_data',
                'EVENT_MANIPULATION' => 'UPDATE',
                'ACTION_TIMING' => 'BEFORE',
                'ACTION_STATEMENT' => $body,
            ], 'fail'],
        ];
    }

    /**
     * @param array<string, string>|null $row
     */
    #[DataProvider('planProvider')]
    public function testThePlanMatchesTheWholeTrigger(?array $row, string $plan): void
    {
        $statement = AuditLogGrantPlan::triggerStatements()[0];

        $this->assertSame($plan, AuditLogPrivilegeApplicator::planForRow($statement, $row));
    }

    public function testTriggerNamesMatchGeneratedStatements(): void
    {
        self::assertSame([
            'audit_log_block_update',
            'audit_log_block_delete',
            'audit_log_comment_block_update',
            'audit_log_comment_block_delete',
            'audit_log_anchor_block_delete',
        ], AuditLogGrantPlan::triggerNames());
        self::assertNull(AuditLogGrantPlan::triggerName('SELECT 1'));
    }
}
