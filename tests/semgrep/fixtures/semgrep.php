<?php

declare(strict_types=1);

// Test cases for the custom rules in /semgrep.yaml. Run them with:
//   semgrep --test --config semgrep.yaml tests/semgrep/fixtures/semgrep.php
// Each "ruleid:" comment marks a line the rule must report, and each "ok:"
// comment a line it must not. Double-quoted strings appear only where a case
// is about interpolation or about double-quoted literals.

use OpenEMR\Common\Database\QueryUtils;

// Legacy library/sql.inc.php functions

// ruleid: openemr-sql-injection-dynamic-query
sqlStatement('SELECT * FROM patient_data WHERE pid = ' . $pid);
// ruleid: openemr-sql-injection-dynamic-query
sqlQuery('SELECT * FROM patient_data WHERE pid = ' . $pid . ' LIMIT 1');
// ruleid: openemr-sql-injection-dynamic-query
sqlStatement("SELECT * FROM patient_data WHERE pid = $pid");
// ruleid: openemr-sql-injection-dynamic-query
sqlQuery("SELECT * FROM patient_data WHERE pid = {$row['pid']}");
// ruleid: openemr-sql-injection-dynamic-query
sqlStatementNoLog('SELECT * FROM patient_data WHERE pid = ' . $pid);
// ruleid: openemr-sql-injection-dynamic-query
sqlInsert("INSERT INTO transactions SET $sets", $binds);
// ruleid: openemr-sql-injection-dynamic-query
privQuery('SELECT * FROM users_secure WHERE username = ' . $username);
// ruleid: openemr-sql-injection-dynamic-query
sqlStatement('SELECT * FROM ' . $table . ' WHERE id = ?', [$id]);
// ruleid: openemr-sql-injection-dynamic-query
sqlStatement('SELECT * FROM patient_data WHERE pid = ' . "$pid");
// ruleid: openemr-sql-injection-dynamic-query
sqlStatement('SELECT * FROM lists WHERE id IN (' . implode(',', array_fill(0, 1, $pid)) . ')');
// ruleid: openemr-sql-injection-dynamic-query
sqlStatement('SELECT * FROM lists WHERE id IN (' . str_repeat("$pid", 1) . ')');
// ruleid: openemr-sql-injection-dynamic-query
sqlStatement('SELECT * FROM lists WHERE id IN (' . rtrim(str_repeat("$pid,", 2), ',') . ')');

// ok: openemr-sql-injection-dynamic-query
sqlStatement('SELECT * FROM patient_data WHERE pid = ?', [$pid]);
// ok: openemr-sql-injection-dynamic-query
sqlStatement("SELECT * FROM patient_data WHERE pid = ?", [$pid]);
// Concatenated literals stay literal.
// ok: openemr-sql-injection-dynamic-query
sqlStatement('SELECT * FROM patient_data ' . 'WHERE pid = ?', [$pid]);
// ok: openemr-sql-injection-dynamic-query
sqlStatement("SELECT * FROM patient_data " . "WHERE pid = ?", [$pid]);
// ok: openemr-sql-injection-dynamic-query
sqlStatement('SELECT * FROM ' . escape_table_name($table) . ' WHERE id = ?', [$id]);
// ok: openemr-sql-injection-dynamic-query
sqlQuery('SELECT ' . escape_sql_column_name($column, ['lists']) . ' FROM lists WHERE id = ?', [$id]);
// ok: openemr-sql-injection-dynamic-query
sqlStatement('SELECT * FROM lists ORDER BY date ' . escape_sort_order($direction));
// ok: openemr-sql-injection-dynamic-query
sqlStatement('SELECT * FROM lists ORDER BY date ' . ($descending ? 'DESC' : 'ASC'));
// ok: openemr-sql-injection-dynamic-query
sqlStatement($sql, $binds);

// QueryUtils

// ruleid: openemr-sql-injection-dynamic-query
QueryUtils::fetchRecords('SELECT * FROM lists WHERE pid = ' . $pid);
// ruleid: openemr-sql-injection-dynamic-query
QueryUtils::querySingleRow("SELECT * FROM lists WHERE pid = $pid");
// ruleid: openemr-sql-injection-dynamic-query
QueryUtils::sqlStatementThrowException('DELETE FROM lists WHERE id = ' . $id);
// ruleid: openemr-sql-injection-dynamic-query
QueryUtils::fetchSingleValue('SELECT title FROM lists WHERE id = ' . $id, 'title');
// ruleid: openemr-sql-injection-dynamic-query
QueryUtils::sqlInsert('INSERT INTO lists SET ' . $setClause, $binds);
// ruleid: openemr-sql-injection-dynamic-query
\OpenEMR\Common\Database\QueryUtils::fetchRecords('SELECT * FROM lists WHERE pid = ' . $pid);
// LIMIT and OFFSET take "?" placeholders with int-cast binds, not casts in the SQL.
// ruleid: openemr-sql-injection-dynamic-query
QueryUtils::fetchRecords('SELECT * FROM lists LIMIT ' . (int) $limit);
// ruleid: openemr-sql-injection-dynamic-query
QueryUtils::fetchRecords('SELECT * FROM lists LIMIT ' . intval($limit));

// ok: openemr-sql-injection-dynamic-query
QueryUtils::fetchRecords('SELECT * FROM lists WHERE pid = ?', [$pid]);
// ok: openemr-sql-injection-dynamic-query
QueryUtils::fetchRecords('SELECT * FROM lists LIMIT ?', [(int) $limit]);
// ok: openemr-sql-injection-dynamic-query
QueryUtils::fetchRecords('SELECT * FROM ' . QueryUtils::escapeTableName($table) . ' WHERE id = ?', [$id]);
// ok: openemr-sql-injection-dynamic-query
QueryUtils::fetchRecords('SELECT * FROM lists WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
// ok: openemr-sql-injection-dynamic-query
QueryUtils::fetchRecords('SELECT * FROM lists WHERE id IN (' . rtrim(str_repeat('?,', count($ids)), ',') . ')', $ids);
// An escaped dollar sign is literal text.
// ok: openemr-sql-injection-dynamic-query
QueryUtils::fetchRecords('SELECT * FROM lists WHERE note LIKE ' . "'%\$%'" . ' AND id = ?', [$id]);
// ok: openemr-sql-injection-dynamic-query
QueryUtils::fetchRecords('SELECT * FROM ' . self::TABLE . ' WHERE id = ?', [$id]);

// Semgrep cannot follow a query that code assembles before the call.
$query = 'SELECT * FROM lists WHERE pid = ' . $pid;
// todoruleid: openemr-sql-injection-dynamic-query
QueryUtils::fetchRecords($query);

// DatabaseQueryTrait

// ruleid: openemr-sql-injection-dynamic-query
$this->fetchRecords('SELECT * FROM lists WHERE pid = ' . $pid);
// ok: openemr-sql-injection-dynamic-query
$this->fetchRecords('SELECT * FROM ' . $this->escapeTableName($table) . ' WHERE id = ?', [$id]);

// Doctrine DBAL, OpenEMR\BC\Database, and ADOdb

// ruleid: openemr-sql-injection-dynamic-query
$connection->executeQuery('SELECT * FROM lists WHERE pid = ' . $pid);
// ruleid: openemr-sql-injection-dynamic-query
$connection->executeStatement("DELETE FROM lists WHERE id = $id");
// ruleid: openemr-sql-injection-dynamic-query
$connection->fetchAllAssociative('SELECT * FROM lists WHERE pid = ' . $pid);
// ruleid: openemr-sql-injection-dynamic-query
$database->fetchOneRow('SELECT * FROM lists WHERE id = ' . $id, []);
// ruleid: openemr-sql-injection-dynamic-query
$GLOBALS['adodb']['db']->Execute('DELETE FROM lists WHERE id = ' . $id);

// ok: openemr-sql-injection-dynamic-query
$connection->executeStatement('DELETE FROM ' . self::TABLE_NAME);
// ok: openemr-sql-injection-dynamic-query
$connection->fetchOne('SELECT title FROM lists WHERE id = ?', [$id]);
