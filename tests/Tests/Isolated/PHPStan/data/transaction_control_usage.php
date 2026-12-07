<?php

/**
 * Fixture for ForbiddenTransactionControlRuleTest: each line that starts,
 * ends or bypasses a transaction other than through
 * QueryUtils::inTransaction(), and look-alikes that don't.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PHPStan\Data;

use Doctrine\DBAL\Connection;
use OpenEMR\Common\Database\QueryUtils;

function transactionControlUsage(\ADODB_mysqli_log $adodb, \mysqli $mysqli, Connection $dbal, mixed $handle, string $table, ?\mysqli $maybeMysqli, ?\ADODB_mysqli_log $maybeAdodb): void
{
    // ADODB's transaction methods
    $adodb->BeginTrans();
    $adodb->CommitTrans();
    $adodb->RollbackTrans();
    $adodb->StartTrans();
    $adodb->FailTrans();
    $adodb->CompleteTrans();
    $adodb->RowLock($table, 'id = 1');
    $adodb->SetTransactionMode('SERIALIZABLE');
    $handle->begintrans();

    // the old wrappers
    sqlBeginTrans();
    sqlCommitTrans();
    sqlRollbackTrans();
    QueryUtils::startTransaction();
    QueryUtils::commitTransaction();
    QueryUtils::rollbackTransaction();

    // mysqli
    $mysqli->begin_transaction();
    $mysqli->commit();
    $mysqli->rollback();
    $handle->autocommit(false);
    $handle->savepoint('a');
    $handle->release_savepoint('a');
    mysqli_begin_transaction($mysqli);
    mysqli_commit($mysqli);
    mysqli_rollback($mysqli);
    mysqli_autocommit($mysqli, false);
    mysqli_savepoint($mysqli, 'a');
    mysqli_release_savepoint($mysqli, 'a');

    // transaction statements sent as queries
    sqlStatement('BEGIN');
    sqlStatement('begin work;');
    QueryUtils::sqlStatementThrowException('START TRANSACTION', []);
    QueryUtils::sqlStatementThrowException('COMMIT', [], true);
    sqlQuery('ROLLBACK');
    $adodb->Execute('SAVEPOINT a');
    $adodb->ExecuteNoLog('RELEASE  SAVEPOINT a');
    $mysqli->query('SET autocommit = 0');
    $mysqli->real_query('SET SESSION autocommit=0');
    $dbal->executeStatement('SET @@session.autocommit = 1');
    $dbal->executeQuery('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    sqlStatement('LOCK TABLES `patient_data` READ');
    sqlStatement("lock tables " . $table . " WRITE");
    sqlStatement('UNLOCK TABLES');
    mysqli_query($mysqli, "XA START 'x'");
    $sql = 'COMMIT';
    sqlStatement($sql);
    QueryUtils::sqlStatementThrowException('/* maintenance */ COMMIT', []);
    sqlStatement("-- note\n  # another\nROLLBACK");
    QueryUtils::sqlStatementThrowException(binds: [], statement: 'START TRANSACTION');
    $adodb->Execute(inputarr: false, sql: 'BEGIN');
    $maybeAdodb?->BeginTrans();
    $maybeMysqli?->commit();
    $maybeMysqli?->query('ROLLBACK');
    QueryUtils::sqlStatementThrowException('/*! COMMIT */', []);
    sqlStatement('/*M!100000 START TRANSACTION */');
    sqlStatement("/*!50000 BEGIN */ ");
    sqlStatement('BEGIN /* maintenance */');
    sqlStatement('/*! BEGIN */ /* maintenance */');
    sqlStatement("BEGIN WORK; -- note\n# another");
    sqlStatement('BEGIN /* maintenance */;');
    sqlStatement('BEGIN /* note */ WORK;');
    $mysqli->multi_query('BEGIN; SELECT 1');
    sqlStatement('START /* maintenance */ TRANSACTION');
    sqlStatement('BEGIN /*! WORK */;');
    sqlStatement("/*! -- note\nCOMMIT */");

    // look-alikes that are fine
    $dbal->beginTransaction();
    $dbal->commit();
    $dbal->rollBack();
    $handle->commit();
    sqlStatement('BEGIN NOT ATOMIC SELECT 1; END');
    sqlStatement('BEGIN /* x */ SELECT 1; END');
    sqlStatement("/*! -- COMMIT\nSELECT 1 */");
    sqlStatement('BEGIN /* x */ SELECT 1; END /* y */');
    sqlStatement('BEGIN /*! NOT ATOMIC SELECT 1 */; END');
    sqlStatement("BEGIN NOT ATOMIC SELECT '/*'; END");
    sqlStatement('SELECT `begin` FROM `x`');
    sqlStatement('UPDATE `x` SET `commit` = 1');
    sqlStatement('/*!40101 SET NAMES utf8mb4 */');
    sqlStatement('/* unterminated COMMIT');
    sqlStatement('/*! unterminated COMMIT');
    $maybeAdodb?->GetOne('SELECT 1');
    sqlStatement('-- only a comment');
    sqlStatement(binds: 'COMMIT');
    sqlStatement($table);
    sqlStatement(...);
    $adodb->Execute(...);
    mysqli_query($mysqli);
    QueryUtils::inTransaction(static fn (): int => 1);
    QueryUtils::fetchRecords('SELECT 1');
    $adodb->GetOne('SELECT 1');
    strtolower('COMMIT');
}
