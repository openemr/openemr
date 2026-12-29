<?php

/**
 * SqlQueryException is thrown when a sql statement error has occurred and allows the system to catch and handle the
 * problem.
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Database;

use Composer\Pcre\Preg;
use Throwable;

class SqlQueryException extends \RuntimeException
{
    /**
     * @param string $sqlStatement The sql statement that threw an error.
     * @param string $message
     * @param int $code
     */
    public function __construct(
        private $sqlStatement = "",
        $message = "",
        $code = 0,
        ?Throwable $previous = null,
        public readonly string $sqlError = "",
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * A statement the database rejected.
     *
     * Many callers show getMessage() to the user, so it holds neither the SQL
     * nor the database error. Both are in getSqlStatement() and $sqlError, and
     * in the message of the previous exception, so that logs and stack traces
     * include them. That message leaves out the values MySQL quotes in the
     * error; $sqlError keeps them, so don't log it.
     */
    public static function forRejectedStatement(string $sqlStatement, string $sqlError): self
    {
        $loggableError = self::withoutValues($sqlError);
        return new self(
            sqlStatement: $sqlStatement,
            message: 'The database rejected a query.',
            previous: new \RuntimeException("SQL error: $loggableError Statement: $sqlStatement"),
            sqlError: $sqlError,
        );
    }

    /**
     * Removes the submitted value from errors such as "Duplicate entry 'x' for
     * key 'pid'" and "Incorrect date value: 'x' for column 'DOB' at row 1".
     *
     * The match runs to the last quote that can end the value, because MySQL
     * does not escape quotes inside it.
     */
    private static function withoutValues(string $sqlError): string
    {
        return Preg::replace(
            "/(Duplicate entry|\\bvalue:?) (?:'.*'(?= for (?:key|column|function)\\b)|'.*'\$)/is",
            "$1 '[value removed]'",
            $sqlError,
        );
    }

    /**
     * @return string The statement that was attempted to execute
     */
    public function getSqlStatement()
    {
        return $this->sqlStatement;
    }
}
