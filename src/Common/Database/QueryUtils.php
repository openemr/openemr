<?php

/**
 * QueryUtils.php  Is a helper class for commonly used database functions.  Eventually everything in the sql.inc.php file
 * could be migrated to this file or at least contained in this namespace.
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2024 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Database;

use ADORecordSet;
use Composer\Pcre\Preg;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEGlobalsBag;
use Throwable;

class QueryUtils
{
    /**
     * @var list<string>|null
     */
    private static ?array $tableListCache = null;

    /** @var array<string, string[]> */
    private static array $tableFieldsCache = [];

    /** @var array<string, list<array<mixed>>> */
    private static array $autoIncrementCache = [];

    /** @var array<string, list<string>> */
    private static array $nullableFieldsCache = [];

    /**
     * Drop memoized schema reads. Required after any DDL executed within the
     * same request (which really shouldn't happen), otherwise subsequent reads
     * report the pre-DDL shape.
     */
    public static function clearSchemaCache(): void
    {
        self::$tableListCache = null;
        self::$tableFieldsCache = [];
        self::$autoIncrementCache = [];
        self::$nullableFieldsCache = [];
    }

    /**
     * Every table name in the current database, used as the allow-list for
     * identifier escaping.
     *
     * @return list<string>
     */
    public static function listTables(): array
    {
        if (self::$tableListCache === null) {
            $res = self::sqlStatementThrowException("SHOW TABLES", [], noLog: true);
            $tables_array = [];
            while ($row = self::fetchArrayFromResultSet($res)) {
                $keys_return = array_keys($row);
                $tableName = $row[$keys_return[0]];
                // SHOW TABLES only ever yields strings; the guard is what proves
                // that to static analysis without casting away the row type.
                if (is_string($tableName)) {
                    $tables_array[] = $tableName;
                }
            }
            self::$tableListCache = $tables_array;
        }

        return self::$tableListCache;
    }

    /**
     * Function that will return an array listing
     * of columns that exist in a table.
     *
     * @param   string  $table sql table
     * @return  string[]
     */
    public static function listTableFields($table)
    {
        if (!array_key_exists($table, self::$tableFieldsCache)) {
            $sql = "SHOW COLUMNS FROM " . self::escapeTableName($table);
            $field_list = [];
            $records = self::fetchRecordsNoLog($sql);
            foreach ($records as $record) {
                $field = $record["Field"] ?? null;
                if (is_string($field)) {
                    $field_list[] = $field;
                }
            }

            self::$tableFieldsCache[$table] = $field_list;
        }

        return self::$tableFieldsCache[$table];
    }

    /**
     * Rows from SHOW COLUMNS describing a table's auto-increment columns.
     *
     * @return list<array<mixed>>
     */
    public static function listAutoIncrementColumns(string $table): array
    {
        if (!array_key_exists($table, self::$autoIncrementCache)) {
            self::$autoIncrementCache[$table] = self::fetchRecordsNoLog(
                "SHOW COLUMNS FROM " . self::escapeTableName($table) . " WHERE extra LIKE ?",
                ['%auto_increment%'],
            );
        }

        return self::$autoIncrementCache[$table];
    }

    /**
     * Names of the columns in a table that accept NULL.
     *
     * @return list<string>
     */
    public static function listNullableTableFields(string $table): array
    {
        if (!array_key_exists($table, self::$nullableFieldsCache)) {
            self::$nullableFieldsCache[$table] = array_values(array_filter(
                self::fetchTableColumn(
                    'SHOW COLUMNS FROM ' . self::escapeTableName($table) . ' WHERE `Null` = ?',
                    'Field',
                    ['YES'],
                ),
                is_string(...),
            ));
        }

        return self::$nullableFieldsCache[$table];
    }

    public static function escapeTableName(string $table): string
    {
        // Reject table names containing backticks to prevent identifier-context injection
        if (str_contains($table, '`')) {
            throw new SqlQueryException("", "ERROR: OpenEMR SQL Escaping ERROR of the following string: " . \errorLogEscape($table));
        }

        // Whitelist against actual tables, then backtick-quote to keep in identifier context
        $tableName = \escape_identifier($table, self::listTables(), true, false);
        return sprintf('`%s`', $tableName);
    }

    /**
     * @param string $columnName
     * @param string[] $tables
     */
    public static function escapeColumnName($columnName, $tables = []): string
    {
        return \escape_sql_column_name($columnName, $tables);
    }

    /**
     * Escape the LIKE wildcard characters (% and _) and the escape character itself in a
     * user-supplied value so that a parameterised LIKE matches the value literally.
     *
     * Binding a parameter quotes the value but does NOT neutralise LIKE wildcards: a bound
     * "50%" still matches "50" followed by anything. Doctrine DBAL behaves the same way - it
     * has no automatic LIKE-wildcard escaping - so these metacharacters must be escaped by
     * hand regardless of the driver. The caller still supplies the surrounding "%"/"_" that
     * define the match shape (prefix, suffix, contains); this escapes only the literal part.
     *
     * Uses the backslash escape character that MySQL/MariaDB apply to LIKE by default, so no
     * explicit ESCAPE clause is required.
     */
    public static function escapeForLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }

    /**
     * @param string $sqlStatement
     * @param mixed[] $binds
     * @return list<array<mixed>>
     */
    public static function fetchRecordsNoLog($sqlStatement, $binds = []): array
    {
        // Below line is to avoid a nasty bug in windows.
        if (empty($binds)) {
            $binds = false;
        }

        $recordset = self::getADODB()->ExecuteNoLog($sqlStatement, $binds);

        if ($recordset === false) {
            throw self::rejectedStatement($sqlStatement, noLog: true);
        }
        $list = [];
        while ($record = self::fetchArrayFromResultSet($recordset)) {
            $list[] = $record;
        }
        return $list;
    }
    /**
     * Executes the SQL statement passed in and returns a list of all of the values contained in the column
     *
     * @param string $sqlStatement
     * @param string $column column you want returned
     * @param mixed[] $binds
     * @throws SqlQueryException Thrown if there is an error in the database executing the statement
     * @return list<mixed>
     */
    public static function fetchTableColumn($sqlStatement, $column, $binds = []): array
    {
        $recordSet = self::sqlStatementThrowException($sqlStatement, $binds);
        $list = [];
        while ($record = self::fetchArrayFromResultSet($recordSet)) {
            $list[] = $record[$column] ?? null;
        }
        return $list;
    }

    /**
     * @param string $sqlStatement
     * @param string $column
     * @param mixed[] $binds
     */
    public static function fetchSingleValue($sqlStatement, $column, $binds = [])
    {
        $records = self::fetchTableColumn($sqlStatement, $column, $binds);
        return $records[0] ?? null;
    }

    /**
     * @param string $sqlStatement
     * @param mixed[] $binds
     * @param bool $noLog
     * @return list<array<mixed>>
     */
    public static function fetchRecords($sqlStatement, $binds = [], $noLog = false): array
    {
        $result = self::sqlStatementThrowException($sqlStatement, $binds, $noLog);
        $list = [];
        while ($record = self::fetchArrayFromResultSet($result)) {
            $list[] = $record;
        }
        return $list;
    }

    /**
     * Executes the sql statement and returns an associative array for a single column of a table
     *
     * @param string $sqlStatement The statement to run
     * @param string $column The column you want returned
     * @param mixed[] $binds
     * @throws SqlQueryException Thrown if there is an error in the database executing the statement
     * @return array<mixed>
     */
    public static function fetchTableColumnAssoc($sqlStatement, $column, $binds = []): array
    {
        $recordSet = self::sqlStatementThrowException($sqlStatement, $binds);
        $list = [];
        while ($record = self::fetchArrayFromResultSet($recordSet)) {
            $list[$column] = $record[$column] ?? null;
        }
        return $list;
    }

    /**
     * Returns a row (as an array) from a sql recordset.
     *
     * Function that will allow use of the adodb binding
     * feature to prevent sql-injection.
     * It will act upon the object returned from the
     * sqlStatement() function.
     *
     * @param ADORecordSet|false $resultSet
     * @return array<mixed>|false
     */
    public static function fetchArrayFromResultSet($resultSet)
    {
        // treat as an adodb recordset
        if ($resultSet === false) {
            return false;
        }

        if ($resultSet->EOF ?? '') {
            return false;
        }

        // ensure it's an object (ie. is set)
        if (!is_object($resultSet)) {
            return false;
        }

        return $resultSet->FetchRow();
    }

    /**
     * Standard sql query in OpenEMR.
     *
     * Function that will allow use of the adodb binding
     * feature to prevent sql-injection. Will continue to
     * be compatible with previous function calls that do
     * not use binding.
     * It will return a recordset object.
     * The sqlFetchArray() function should be used to
     * utilize the return object.
     *
     * @param string $statement query
     * @param mixed[] $binds binded variables array (optional)
     * @param bool $noLog if true the sql statement bypasses the database logger, false logs the sql statement
     * @throws SqlQueryException Thrown if there is an error in the database executing the statement
     * @return ADORecordSet
     */
    public static function sqlStatementThrowException($statement, $binds = [], $noLog = false)
    {
        // Below line is to avoid a nasty bug in windows.
        if (empty($binds)) {
            $binds = false;
        }

        // Run a adodb execute
        // Note the auditSQLEvent function is embedded in the
        //   Execute function.
        if ($noLog) {
            $recordset = self::getADODB()->ExecuteNoLog($statement, $binds);
        } else {
            $recordset = self::getADODB()->Execute($statement, $binds, true);
        }
        if ($recordset === false) {
            throw self::rejectedStatement($statement, $noLog);
        }
        return $recordset;
    }

    /**
     * Logs the statement the database just rejected and returns the exception to throw.
     *
     * The log entry is written here because many callers log only the
     * exception's message, which does not say what failed. It leaves out the
     * bound values, which can be patient data or secrets, and the database
     * error text, which can quote one of them.
     *
     * @param bool $noLog Whether the statement ran through ExecuteNoLog(). Only
     *     Execute() saves its error in the globals, so after ExecuteNoLog() they
     *     can hold an earlier statement's error; the connection has the right one.
     */
    private static function rejectedStatement(string $statement, bool $noLog = false): SqlQueryException
    {
        if ($noLog) {
            $connection = self::getADODB();
            $error = (string) $connection->ErrorMsg();
            $errorNumber = (int) $connection->ErrorNo();
        } else {
            $error = self::getLastError();
            $errorNumber = OEGlobalsBag::getInstance()->getInt('last_mysql_error_no');
        }
        $exception = SqlQueryException::forRejectedStatement($statement, $error, $errorNumber);
        // A warning, because some callers expect a failure and retry.
        // It lists the call sites instead of passing the exception, whose trace
        // includes the callers' arguments when zend.exception_ignore_args is off.
        ServiceContainer::getLogger()->warning('The database rejected a query', [
            'sql' => $statement,
            'errorNumber' => $errorNumber,
            'calledFrom' => array_map(
                static fn(array $frame): string => ($frame['file'] ?? '[internal]') . ':' . ($frame['line'] ?? 0),
                $exception->getTrace(),
            ),
        ]);
        return $exception;
    }

    /**
     * @param string $tableName Table name to check if it exists must conform to the following regex ^[a-zA-Z_]{1}[a-zA-Z0-9_]{1,63}$
     */
    public static function existsTable($tableName): bool
    {
        if (!Preg::isMatch('/^[a-zA-Z_][a-zA-Z0-9_]{1,63}$/D', (string) $tableName)) {
            return false; // don't allow invalid table names
        }
        $query = "SELECT 1 as id FROM `$tableName` LIMIT 1";
        // Ask the connection directly: a missing table is an answer here, not a failure to log.
        return self::getADODB()->ExecuteNoLog($query) !== false;
    }

    /**
     * Sql insert query in OpenEMR.
     *  Only use this function if you need to have the
     *  id returned. If doing an insert query and do
     *  not need the id returned, then use the
     *  sqlStatement function instead.
     *
     * Function that will allow use of the adodb binding
     * feature to prevent sql-injection. This function
     * is specialized for insert function and will return
     * the last id generated from the insert.
     *
     * @param string $statement query
     * @param mixed[] $binds binded variables array (optional)
     * @throws SqlQueryException Thrown if there is an error in the database executing the statement
     * @return int Last id generated from the sql insert command
     */
    public static function sqlInsert($statement, $binds = [])
    {
        // Below line is to avoid a nasty bug in windows.
        if (empty($binds)) {
            $binds = false;
        }

        // Run a adodb execute
        // Note the auditSQLEvent function is embedded in the
        //   Execute function.
        $recordset = self::getADODB()->Execute($statement, $binds, true);
        if ($recordset === false) {
            throw self::rejectedStatement($statement);
        }

        // Return the correct last id generated using function
        //   that is safe with the audit engine.
        return OEGlobalsBag::getInstance()->get('lastidado') > 0 ? OEGlobalsBag::getInstance()->get('lastidado') : OEGlobalsBag::getInstance()->get('adodb')['db']->Insert_ID();
    }

    /**
     * Inserts a row without recording its SQL or bound values in the query audit log.
     *
     * @param list<mixed> $binds
     * @throws SqlQueryException
     */
    public static function sqlInsertNoLog(string $statement, array $binds = []): int
    {
        self::sqlStatementThrowException($statement, $binds, true);
        return self::getADODB()->Insert_ID();
    }

    /**
     * Shared getter for SQL selects.
     *
     * @param string $sqlUpToFromStatement - The sql string up to (and including) the FROM line.
     * @param mixed $map array{
     *   data?: mixed,
     *   where?: string,
     *   order?: string,
     *   join?: string,
     *   limit?: int,
     * } $map - Query information (where clause(s), join clause(s), order, data, etc).
     * @throws SqlQueryException If the query is invalid
     * @return ?array list of associative arrays, or for a limit of 1 the single row (null if none matched)
     */
    public static function selectHelper($sqlUpToFromStatement, $map): ?array
    {
        $where = $map["where"] ?? null;
        $data  = isset($map["data"]) && is_array($map['data']) ? $map["data"]  : [];
        $join  = $map["join"] ?? null;
        $order = $map["order"] ?? null;
        $limit = isset($map["limit"]) ? intval($map["limit"]) : null;

        $sql = $sqlUpToFromStatement;

        $sql .= !empty($join)  ? " " . $join        : "";
        $sql .= !empty($where) ? " " . $where       : "";
        $sql .= !empty($order) ? " " . $order       : "";
        $sql .= !empty($limit) ? " LIMIT " . $limit : "";

        $multipleResults = self::sqlStatementThrowException($sql, $data);

        $results = [];

        while ($row = self::fetchArrayFromResultSet($multipleResults)) {
            $results[] = $row;
        }

        if ($limit === 1) {
            return $results[0] ?? null;
        }

        return $results;
    }

    /**
     * @return int
     */
    public static function generateId()
    {
        return self::getADODB()->GenID("sequences");
    }

    /**
     * @return int
     */
    public static function ediGenerateId()
    {
        return self::getADODB()->GenID("edi_sequences");
    }

    public static function startTransaction(): void
    {
        self::getADODB()->BeginTrans();
    }

    /**
     * Commits the transaction that startTransaction() began.
     *
     * The connection is out of the transaction afterwards even when this
     * throws. A failed COMMIT means the server did not commit the writes,
     * except when the connection drops while the COMMIT is in flight: then
     * nobody knows whether it did.
     *
     * The exception's code is the driver's error number, so a caller can
     * tell a deadlock, after which the server rolled back and a retry is
     * safe, from a lost connection, where a retry may write twice.
     *
     * @throws SqlQueryException if the COMMIT statement failed, for example
     *     because the connection was lost
     */
    public static function commitTransaction(): void
    {
        if (self::getADODB()->CommitTrans() !== true) {
            throw new SqlQueryException(
                'COMMIT',
                'The transaction could not be committed',
                OEGlobalsBag::getInstance()->getInt('last_mysql_error_no'),
                sqlError: self::getLastError(),
            );
        }
    }

    public static function rollbackTransaction(): void
    {
        self::getADODB()->RollbackTrans();
    }

    /**
     * Runs the $action within a database transaction, automatically committing
     * it on success and rolling back if there's an exception. When $action
     * returns but the commit fails, it throws commitTransaction()'s
     * SqlQueryException.
     *
     * @phpstan-template T
     * @param callable(): T $action
     * @return T
     */
    public static function inTransaction(callable $action): mixed
    {
        self::startTransaction();
        try {
            $return = $action();
            self::commitTransaction();
            return $return;
        } catch (Throwable $e) {
            self::rollbackTransaction();
            throw $e;
        }
    }

    /**
     * Like inTransaction(), but transactions that $action's own callees
     * start (inTransaction(), startTransaction() and so on, as many services
     * do) join this one instead of committing it.
     *
     * Plain transactions don't nest: each one sends BEGIN, which commits
     * whatever came before it. This uses ADODB's smart transactions, which
     * turn the inner begin, commit and rollback calls into no-ops, so
     * everything $action writes is committed or rolled back together.
     *
     * An inner rollback is one of those no-ops: it undoes nothing until this
     * block ends, and then only if the exception reaches it. A callee that
     * catches its own failure and carries on has its writes committed with
     * the rest.
     *
     * A failed COMMIT at the end throws, like a database error inside the
     * block does.
     *
     * @phpstan-template T
     * @param callable(): T $action
     * @return T
     */
    public static function inOuterTransaction(callable $action): mixed
    {
        $database = self::getADODB();
        $database->StartTrans();
        try {
            $return = $action();
        } catch (Throwable $e) {
            $database->FailTrans();
            $database->CompleteTrans();
            throw $e;
        }
        if ($database->CompleteTrans() !== true) {
            throw new \RuntimeException('The transaction failed and its writes may not have been saved');
        }
        return $return;
    }

    /**
     * @return int
     */
    public static function getLastInsertId()
    {
        // Return the correct last id generated using function
        //   that is safe with the audit engine.
        return (OEGlobalsBag::getInstance()->get('lastidado') ?? 0) > 0 ? OEGlobalsBag::getInstance()->get('lastidado') : OEGlobalsBag::getInstance()->get('adodb')['db']->Insert_ID();
    }

    /**
     * Executes a query and returns the first row as an associative array.
     *
     * @param string $sql query
     * @param mixed[] $params binded variables array (optional)
     * @param bool $log if true the sql statement is logged, false bypasses the database logger
     * @throws SqlQueryException Thrown if there is an error in the database executing the statement
     * @return array<mixed>|false
     */
    public static function querySingleRow(string $sql, $params = [], bool $log = true)
    {
        /** @var mixed $params */
        if (!is_array($params)) {
            ServiceContainer::getLogger()->debug('Non-array $params passed to {method}: {trace}', [
                'method' => __METHOD__,
                'trace' => (new \Exception())->getTraceAsString(),
            ]);
        }
        $result = self::sqlStatementThrowException($sql, $params, noLog: !$log);
        return self::fetchArrayFromResultSet($result);
    }

    /**
     * Returns the number of rows affected by the last INSERT, UPDATE, or DELETE query.
     *
     * @return int|false
     */
    public static function affectedRows()
    {
        return self::getADODB()->Affected_Rows();
    }

    /**
     * Returns the last SQL error message from the database connection.
     *
     * Checks the audit engine's error state first, then falls back to
     * ADODB's ErrorMsg().
     */
    public static function getLastError(): string
    {
        return !empty(OEGlobalsBag::getInstance()->get('last_mysql_error'))
            ? (string) OEGlobalsBag::getInstance()->get('last_mysql_error')
            : (string) OEGlobalsBag::getInstance()->get('adodb')['db']->ErrorMsg();
    }

    /**
     * Whether a transaction is open on the application connection, from startTransaction(),
     * inTransaction() or inOuterTransaction().
     */
    public static function isInTransaction(): bool
    {
        $database = self::getADODB();

        return (is_int($database->transOff) && $database->transOff > 0)
            || (is_int($database->transCnt) && $database->transCnt > 0);
    }

    /**
     * @return \ADODB_mysqli_log
     */
    private static function getADODB()
    {
        if (!function_exists('sqlQuery')) {
            // GROSS HACK: if if the first query run goes through QueryUtils
            // rather than the global functions, the connection may not have
            // been set up yet.
            require_once __DIR__ . '/../../../library/sql.inc.php';
        }

        return OEGlobalsBag::getInstance()->get('adodb')['db'];
    }
}
