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

use SensitiveParameter;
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
        #[SensitiveParameter] public readonly string $sqlError = "",
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * A statement the database rejected.
     *
     * Many callers show getMessage() to the user, so it holds neither the SQL
     * nor the database error. Both are in getSqlStatement() and $sqlError.
     *
     * The previous exception's message has the SQL and the error number, so
     * that logs and stack traces include them. It leaves out the error text,
     * which can quote a submitted value ("Duplicate entry 'x' for key 'ss'")
     * and whose wording depends on the server's version and language. $sqlError
     * holds that text, so don't log it.
     */
    public static function forRejectedStatement(
        string $sqlStatement,
        #[SensitiveParameter] string $sqlError,
        int $sqlErrorNumber,
    ): self {
        return new self(
            sqlStatement: $sqlStatement,
            message: 'The database rejected a query.',
            previous: new \RuntimeException("SQL error number: $sqlErrorNumber. Statement: $sqlStatement"),
            sqlError: $sqlError,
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
