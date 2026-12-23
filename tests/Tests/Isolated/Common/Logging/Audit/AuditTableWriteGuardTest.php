<?php

/**
 * Tests for the audit-table write guard.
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
use OpenEMR\Common\Logging\Audit\AuditTableWriteGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AuditTableWriteGuardTest extends TestCase
{
    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function statementProvider(): array
    {
        return [
            'delete log' => ['DELETE FROM log WHERE id = 1', true],
            'delete quoted log' => ['DELETE FROM `log` WHERE id = 1', true],
            'update comment' => ['UPDATE log_comment_encrypt SET checksum = 1', true],
            'truncate anchor' => ['TRUNCATE TABLE log_chain_anchor', true],
            'drop log' => ['DROP TABLE log', true],
            'drop if exists' => ['DROP TABLE IF EXISTS log', true],
            'drop listed with another table' => ['DROP TABLE other_table, log', true],
            'alter anchor' => ['ALTER TABLE log_chain_anchor ADD COLUMN extra int', true],
            'rename log away' => ['RENAME TABLE log TO log_backup', true],
            'rename onto log' => ['RENAME TABLE other_table TO log', true],
            'rename onto log with a trailing semicolon' => ['RENAME TABLE other_table TO log;', true],
            'rename log away with a trailing semicolon' => ['RENAME TABLE log TO other_table;', true],
            'rename another table with a trailing semicolon' => ['RENAME TABLE other_table TO backup;', false],
            'select log' => ['SELECT id FROM log WHERE id = 1', false],
            'insert log' => ['INSERT INTO log (event) VALUES (1)', false],
            'delete other' => ['DELETE FROM login_mfa_registrations WHERE user_id = 1', false],
            'update patient' => ['UPDATE patient_data SET fname = 1 WHERE pid = 1', false],
            'literal mentions log' => ["UPDATE list_options SET notes = 'see log' WHERE list_id = 'x'", false],
            'from inside a literal' => ["UPDATE list_options SET notes = 'read from log' WHERE list_id = 'x'", false],
            'hyphenated database qualifier' => ['TRUNCATE TABLE `open-emr`.`log`', true],
            'quoted qualifier of another table' => ['DELETE FROM `other-db`.`other_table`', false],
            'drop with a trailing semicolon' => ['DROP TABLE other_table, log;', true],
            'comment then delete' => ['/* note */ DELETE FROM log WHERE id = 1', true],
            'truncate with an internal comment' => ['TRUNCATE TABLE /* note */ log', true],
            'a quoted comment is not a statement comment' => ["UPDATE patient_data SET fname = '/* log */' WHERE pid = 1", false],
            'update ignore log' => ['UPDATE IGNORE log SET comments = 1 WHERE id = 1', true],
            'update ignore glued to log' => ['UPDATE IGNORE`log` SET comments = 1 WHERE id = 1', true],
            'replace delayed glued to log' => ['REPLACE DELAYED`log` (id, comments) VALUES (1, \'x\')', true],
            'update ignore glued to another table' => ['UPDATE IGNORE`patient_data` SET fname = 1 WHERE pid = 1', false],
            'update low priority log' => ['UPDATE LOW_PRIORITY IGNORE log_comment_encrypt SET checksum = 1', true],
            'insert duplicate updates log' => ["INSERT INTO log (id, comments) VALUES (1, 'x') ON DUPLICATE KEY UPDATE comments = 'x'", true],
            'insert duplicate updates another table' => ["INSERT INTO patient_data (pid) VALUES (1) ON DUPLICATE KEY UPDATE fname = 'a'", false],
            'insert ignore still appends' => ['INSERT IGNORE INTO log (event) VALUES (1)', false],
            'update ignore another table' => ['UPDATE IGNORE patient_data SET fname = 1 WHERE pid = 1', false],
            'versioned truncate' => ['/*!50000 TRUNCATE TABLE log */', true],
            'versioned comment hides truncate' => ["/*!50000 --\x01 note\nTRUNCATE TABLE log */", true],
            'with update log' => ["WITH chosen AS (SELECT 1 AS target_id) UPDATE log SET comments = 'x' WHERE id = (SELECT target_id FROM chosen)", true],
            'with update reads log' => ["WITH chosen AS (SELECT 1 FROM log) UPDATE patient_data SET fname = 'x' WHERE pid = 1", false],
            'with select mentioning update in a literal is allowed' => ["WITH c AS (SELECT 1) SELECT * FROM log WHERE e='update'", false],
            'with select mentioning delete in a literal is allowed' => ["WITH c AS (SELECT 1) SELECT * FROM log WHERE event = 'delete'", false],
            'subquery reads log' => ["UPDATE patient_data SET fname = 'x' WHERE pid = 1 AND EXISTS (SELECT 1 FROM log)", false],
            'parenthesized update' => ['UPDATE (log) SET comments = 1 WHERE id = 1', true],
            'parenthesized quoted log' => ["UPDATE (`log`) SET comments = 'x' WHERE id = 1", true],
            'log joined to a nested select' => ["UPDATE (log AS l JOIN (SELECT 1 AS pid) AS p ON p.pid = l.patient_id) SET l.comments = 'x'", true],
            'star slash inside a string does not end the comment' => ["/*!50000 UPDATE patient_data AS p JOIN lists AS s ON p.fname = '*/#' JOIN log AS l ON p.pid = l.patient_id SET l.comments = 'x' */", true],
            'apostrophe in an ordinary comment does not hide the statement' => ["/* don't */ TRUNCATE TABLE log", true],
            'apostrophe after M in an ordinary comment does not hide the statement' => ["/*More's note*/ TRUNCATE TABLE log", true],
            'apostrophe after m in an ordinary comment does not hide the statement' => ["/*migration's note*/ DELETE FROM log WHERE id = 1", true],
            'line comment inside an executable comment does not hide the statement' => ["/*!50000 -- don't\n*/ TRUNCATE TABLE log", true],
            'hash comment inside an executable comment does not hide the statement' => ["/*!50000 # don't\n*/ TRUNCATE TABLE log", true],
            'replacing the audit table is rejected' => ['CREATE OR REPLACE TABLE log (id int)', true],
            'replacing a qualified audit table is rejected' => ['CREATE OR REPLACE TABLE openemr.log (id int)', true],
            'replacing another table is allowed' => ['CREATE OR REPLACE TABLE patient_data (id int)', false],
            'replacing a glued audit table is rejected' => ['CREATE OR REPLACE TABLE`log` (id int)', true],
            'replacing an audit trigger is rejected' => ["CREATE OR REPLACE TRIGGER audit_log_block_update BEFORE UPDATE ON log FOR EACH ROW SET @noop = 1", true],
            'replacing an audit trigger with a definer is rejected' => ["CREATE OR REPLACE DEFINER=`root`@`localhost` TRIGGER `audit_log_block_delete` BEFORE DELETE ON log FOR EACH ROW SET @noop = 1", true],
            'replacing another trigger is allowed' => ["CREATE OR REPLACE TRIGGER other_trigger BEFORE UPDATE ON patient_data FOR EACH ROW SET @noop = 1", false],
            'a definer with spaces around @ still names the audit trigger' => ["CREATE OR REPLACE DEFINER = 'root' @ 'localhost' TRIGGER audit_log_block_update BEFORE UPDATE ON log FOR EACH ROW SET @noop = 1", true],
            'current user parentheses still name the audit trigger' => ["CREATE OR REPLACE DEFINER = CURRENT_USER () TRIGGER audit_log_block_update BEFORE UPDATE ON log FOR EACH ROW SET @noop = 1", true],
            'a definer glued to the trigger keyword still names it' => ["CREATE OR REPLACE DEFINER=`root`@`localhost`TRIGGER audit_log_block_update BEFORE UPDATE ON log FOR EACH ROW SET @noop = 1", true],
            'trigger inside the definer host is not the keyword' => ["CREATE OR REPLACE DEFINER = 'root'@'trigger.local' TRIGGER audit_log_block_update BEFORE UPDATE ON log FOR EACH ROW SET @noop = 1", true],
            'trigger inside the definer user is not the keyword' => ["CREATE OR REPLACE DEFINER = 'trigger'@'localhost' TRIGGER audit_log_block_update BEFORE UPDATE ON log FOR EACH ROW SET @noop = 1", true],
            'a quoted definer user named trigger is not the keyword' => ["CREATE OR REPLACE DEFINER = `trigger`@`localhost` TRIGGER audit_log_block_update BEFORE UPDATE ON log FOR EACH ROW SET @noop = 1", true],
            'loading rows into the audit table is rejected' => ["LOAD DATA INFILE '/tmp/x' REPLACE INTO TABLE log", true],
            'a local load into the audit table is rejected' => ["LOAD DATA LOCAL INFILE '/tmp/x' REPLACE INTO TABLE log", true],
            'loading xml into the audit table is rejected' => ["LOAD XML LOCAL INFILE '/tmp/x' INTO TABLE log", true],
            'a path that mentions the audit table does not count' => ["LOAD DATA INFILE '/tmp/into table log' INTO TABLE patient_data", false],
            'a glued load into the audit table is rejected' => ["LOAD DATA INFILE '/tmp/x' REPLACE INTO TABLE`log`", true],
            'a glued xml load into the audit table is rejected' => ["LOAD XML LOCAL INFILE '/tmp/x' INTO TABLE`log`", true],
            'a straight join into the audit table is rejected' => ["UPDATE patient_data STRAIGHT_JOIN log ON log.patient_id = patient_data.pid SET log.event = 'tampered' WHERE log.id = 1", true],
            'a straight join of another table is allowed' => ["UPDATE patient_data STRAIGHT_JOIN insurance_data ON insurance_data.pid = patient_data.pid SET insurance_data.type = 'a'", false],
            'a glued restrict on the audit table is rejected' => ['DROP TABLE IF EXISTS `log`RESTRICT', true],
            'a glued cascade on the audit table is rejected' => ['DROP TABLE IF EXISTS `log`CASCADE', true],
            'a table whose name ends in restrict is allowed' => ['DROP TABLE logRESTRICT', false],
            'alter if exists on the audit table is rejected' => ['ALTER TABLE IF EXISTS log DROP COLUMN event', true],
            'alter if exists on another table is allowed' => ['ALTER TABLE IF EXISTS patient_data DROP COLUMN event', false],
            'an odbc join into the audit table is rejected' => ["UPDATE { OJ log LEFT OUTER JOIN patient_data ON log.patient_id = patient_data.pid } SET log.event = 'tampered' WHERE log.id = 1", true],
            'an odbc join of another table is allowed' => ["UPDATE { OJ insurance_data LEFT OUTER JOIN patient_data ON insurance_data.pid = patient_data.pid } SET insurance_data.type = 'a'", false],
            'a dollar schema on the audit table is rejected' => ['DELETE FROM openemr$1.log WHERE id = 1', true],
            'a dollar schema on another table is allowed' => ['DELETE FROM openemr$1.patient_data WHERE pid = 1', false],
            'a dollar in the definer account is not the keyword' => ["CREATE OR REPLACE DEFINER = trigger$1@localhost TRIGGER audit_log_block_update BEFORE UPDATE ON log FOR EACH ROW SET @a = 1", true],
            'a doubled backtick in the schema is rejected' => ['DELETE FROM `openemr``1`.`log` WHERE id = 1', true],
            'a doubled backtick in another schema is allowed' => ['DELETE FROM `openemr``1`.`patient_data` WHERE pid = 1', false],
            'analyze delete of the audit table is rejected' => ['ANALYZE DELETE FROM log WHERE id = 1', true],
            'analyze update of the audit table is rejected' => ["ANALYZE UPDATE log SET event = 'x' WHERE id = 1", true],
            'analyze table does not change rows' => ['ANALYZE TABLE log', false],
            'analyze format json delete of the audit table is rejected' => ['ANALYZE FORMAT=JSON DELETE FROM log WHERE id = 1', true],
            'analyze format json table does not change rows' => ['ANALYZE FORMAT=JSON TABLE log', false],
            'a non-ascii schema on the audit table is rejected' => ['DELETE FROM café.log WHERE id = 1', true],
            'a non-ascii schema on another table is allowed' => ['DELETE FROM café.patient_data WHERE pid = 1', false],
            'delete using the audit table' => ['DELETE FROM l USING log AS l WHERE l.id = 1', true],
            'delete using a quoted audit table' => ['DELETE FROM l USING `log` AS l WHERE l.id = 1', true],
            'join using a column is not an audit table' => ['DELETE FROM patient_data JOIN lists USING (pid) WHERE patient_data.pid = 1', false],
            'parenthesized join updates log' => ["UPDATE (log AS l JOIN patient_data AS p ON p.pid = l.patient_id) SET l.comments = 'x' WHERE l.id = 1", true],
            'parenthesized join of another table' => ["UPDATE (patient_data AS p JOIN lists AS l ON l.pid = p.pid) SET p.fname = 'a'", false],
            'select inside a quoted join condition still updates log' => ["UPDATE (log AS l JOIN patient_data AS p ON p.fname = 'select') SET l.comments = 'x' WHERE l.id = 1", true],
            'a quoted parenthesis still updates log' => ["UPDATE (log AS l JOIN patient_data AS p ON p.fname = '(') SET l.comments = 'x' WHERE l.id = 1", true],
            'quoted upsert words still append' => ["INSERT INTO log (comments) VALUES ('on duplicate key update')", false],
            'replace log without into' => ["REPLACE log (id, comments) VALUES (1, 'x')", true],
            'replace delayed into log' => ["REPLACE DELAYED INTO log (id, comments) VALUES (1, 'x')", true],
            'replace another table' => ['REPLACE INTO patient_data (pid) VALUES (1)', false],
            'insert duplicate without into' => ["INSERT log (id, comments) VALUES (1, 'x') ON DUPLICATE KEY UPDATE comments = 'x'", true],
            'plain insert without into still appends' => ['INSERT log (event) VALUES (1)', false],
            'mariadb executable truncate' => ['/*M! TRUNCATE TABLE log */', true],
            'ordinary comment is not executed' => ['/* TRUNCATE TABLE log */', false],
            'spaced database qualifier' => ['TRUNCATE TABLE `openemr` . `log`', true],
            'multi-table update of the anchor' => ['UPDATE patient_data, log_chain_anchor SET log_chain_anchor.log_id = 0 WHERE log_chain_anchor.id = 1', true],
            'multi-table update of another table' => ['UPDATE patient_data, lists SET lists.title = 1 WHERE lists.id = 1', false],
            'drop database' => ['DROP DATABASE openemr', true],
            'drop schema if exists' => ['DROP SCHEMA IF EXISTS openemr', true],
            'spaced qualifier upsert' => ["INSERT INTO openemr . log (id) VALUES (1) ON DUPLICATE KEY UPDATE comments = 'x'", true],
            'hyphenated qualifier upsert' => ["INSERT INTO `open-emr`.`log` (id) VALUES (1) ON DUPLICATE KEY UPDATE comments = 'x'", true],
            'form feed comment then truncate' => ["--\f note\nTRUNCATE TABLE log", true],
            'vertical tab comment then delete' => ["--\v note\nDELETE FROM log", true],
            'control comment then truncate' => ["--\x01 note\nTRUNCATE TABLE log", true],
            'null comment then delete' => ["--\x00 note\nDELETE FROM log", true],
            'substitute comment then drop' => ["--\x1a note\nDROP TABLE log", true],
            'delete comment then truncate' => ["--\x7f note\nTRUNCATE TABLE log", true],
            'dashes without whitespace are not a comment' => ["--not a comment\nTRUNCATE TABLE log", false],
            'glued truncate of log' => ['TRUNCATE TABLE`log`', true],
            'glued update of log' => ['UPDATE`log` SET comments = 1', true],
            'glued replace of log' => ["REPLACE`log`(id, comments) VALUES (1, 'x')", true],
            'a select inside an identifier is not the table' => ['UPDATE `not(select)`, lists SET lists.title = 1', false],
            'a parenthesis inside an identifier still names log' => ['UPDATE patient_data AS `a(b` JOIN log SET log.comments = 1', true],
            'a parenthesized identifier still names log' => ['UPDATE `a(b`, log SET log.comments = 1', true],
            'a quote inside an identifier still names log' => ["UPDATE `o'brien`, log SET log.comments = 1", true],
            'leading form feed truncate' => ["\fTRUNCATE TABLE log", true],
            'form feed between comment and delete' => ["-- note\n\fDELETE FROM log", true],
        ];
    }

    #[DataProvider('statementProvider')]
    public function testRejectsChangesToAuditTables(string $sql, bool $rejected): void
    {
        self::assertSame($rejected, AuditTableWriteGuard::rejects($sql));
    }

    public function testDroppingAnAuditTriggerIsRejected(): void
    {
        foreach (AuditLogGrantPlan::triggerStatements() as $create) {
            self::assertSame(1, \Composer\Pcre\Preg::match('/CREATE TRIGGER `([^`]+)`/', $create, $created));
            $name = $created[1];
            self::assertTrue(AuditTableWriteGuard::rejects('DROP TRIGGER IF EXISTS ' . $name));
            self::assertTrue(AuditTableWriteGuard::rejects('DROP TRIGGER `' . $name . '`'));
            self::assertTrue(AuditTableWriteGuard::rejects('DROP TRIGGER `openemr`.`' . $name . '`'));
            self::assertTrue(AuditTableWriteGuard::rejects('DROP TRIGGER`' . $name . '`'));
            self::assertTrue(AuditTableWriteGuard::rejects('DROP TRIGGER IF EXISTS`' . $name . '`'));
        }
        self::assertFalse(AuditTableWriteGuard::rejects('DROP TRIGGER IF EXISTS some_other_trigger'));
    }

    public function testUpgradeMayAlterAnAuditTable(): void
    {
        $alter = "ALTER TABLE `log_comment_encrypt` ADD COLUMN `chain` char(128) DEFAULT NULL";

        self::assertTrue(AuditTableWriteGuard::rejects($alter));
        self::assertTrue(AuditTableWriteGuard::isUpgradeSchemaChange($alter));
        self::assertFalse(AuditTableWriteGuard::isUpgradeSchemaChange('UPDATE log SET comments = 1'));
        self::assertFalse(AuditTableWriteGuard::isUpgradeSchemaChange('DELETE FROM log WHERE id = 1'));
        self::assertFalse(AuditTableWriteGuard::isUpgradeSchemaChange('ALTER TABLE patient_data ADD COLUMN extra int'));
    }

    public function testParsesTheCurrentDatabaseAccount(): void
    {
        self::assertSame(
            ['user' => 'openemr', 'host' => 'localhost'],
            AuditLogGrantPlan::parseAccount("'openemr'@'localhost'"),
        );
    }

    public function testTriggerStatementsCoverTheThreeTables(): void
    {
        $plan = new AuditLogGrantPlan('openemr', 'openemr', 'localhost', 'openemr_audit', 'localhost');
        $sql = implode("\n", $plan->triggerStatements());

        self::assertStringContainsString('BEFORE UPDATE ON `log`', $sql);
        self::assertStringContainsString('BEFORE DELETE ON `log_comment_encrypt`', $sql);
        self::assertStringContainsString('BEFORE DELETE ON `log_chain_anchor`', $sql);
        self::assertStringNotContainsString('BEFORE UPDATE ON `log_chain_anchor`', $sql);
        self::assertStringNotContainsString('DROP TRIGGER', $sql);
    }

    public function testAnchorTriggerWaitsForItsTable(): void
    {
        $plan = new AuditLogGrantPlan('openemr', 'openemr', 'localhost', 'openemr_audit', 'localhost');
        $ready = implode("\n", AuditLogGrantPlan::triggersForKnownTables(
            $plan->triggerStatements(),
            ['log', 'log_comment_encrypt'],
        ));
        $withAnchor = implode("\n", AuditLogGrantPlan::triggersForKnownTables(
            $plan->triggerStatements(),
            ['log', 'log_comment_encrypt', 'log_chain_anchor'],
        ));

        self::assertStringNotContainsString('log_chain_anchor', $ready);
        self::assertStringContainsString('BEFORE UPDATE ON `log`', $ready);
        self::assertStringContainsString('BEFORE DELETE ON `log_chain_anchor`', $withAnchor);
    }

    public function testAccountStatementsKeepTheAnchorUpdate(): void
    {
        $plan = new AuditLogGrantPlan('openemr', 'openemr', 'localhost', 'openemr_audit', 'localhost');
        $sql = implode("\n", $plan->accountStatements('abc123'));

        self::assertStringContainsString("IDENTIFIED BY 'abc123'", $sql);
        self::assertStringContainsString('GRANT SELECT, INSERT, UPDATE ON `openemr`.`log_chain_anchor`', $sql);
        self::assertStringContainsString('GRANT SELECT, INSERT ON `openemr`.`log`', $sql);
        self::assertStringContainsString('GRANT INSERT ON `openemr`.`api_log`', $sql);
        self::assertStringContainsString('GRANT SELECT ON `openemr`.`gacl_aro`', $sql);
        self::assertStringContainsString('GRANT SELECT ON `openemr`.`gacl_groups_aro_map`', $sql);
        self::assertStringContainsString('GRANT SELECT ON `openemr`.`gacl_aro_groups`', $sql);
    }

    /**
     * A dotted, colon, or percent host is still an account name.
     */
    public function testAddressHostsStayValid(): void
    {
        $plan = new AuditLogGrantPlan('openemr', 'openemr', '127.0.0.1', 'oe_audit_abcdef123456', '::1');

        self::assertSame('127.0.0.1', $plan->applicationHost);
        self::assertSame('::1', $plan->auditHost);
    }
}
