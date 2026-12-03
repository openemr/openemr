<?php

/**
 * PHPStan rule: transactions start and end only through QueryUtils.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\PHPStan\Rules;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\PHPStan\Rules\Sql\SqlSinkResolver;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Flags code that starts or ends a transaction other than through
 * QueryUtils::inTransaction(). Two kinds:
 *
 *   - By hand, through the database layer: the ADODB transaction methods
 *     (BeginTrans(), StartTrans(), ...) and the old wrappers (sqlBeginTrans(),
 *     QueryUtils::startTransaction(), ...). ADODB_mysqli_log tracks these and
 *     nests them, but a begin and commit written by hand leave the level open,
 *     or commit part of its work, when an exception or early return skips the
 *     commit or rollback. inTransaction() always ends the level.
 *   - Behind the database layer: mysqli's transaction methods and functions,
 *     and transaction statements sent as a query (BEGIN, COMMIT, SAVEPOINT,
 *     SET autocommit, LOCK TABLES, ...). ADODB_mysqli_log can't see these: a
 *     BEGIN or LOCK TABLES commits the caller's open transaction, and a COMMIT
 *     or ROLLBACK ends it while the caller still thinks it is open.
 *
 * QueryUtils and ADODB_mysqli_log are where transactions are implemented, so
 * they are not checked.
 *
 * @implements Rule<CallLike>
 */
final readonly class ForbiddenTransactionControlRule implements Rule
{
    public const IDENTIFIER = 'openemr.transactionControl';

    private const BY_HAND_ADVICE = 'Use QueryUtils::inTransaction(), which also ends the level when an exception escapes.';

    private const BY_HAND_TIP = 'A level begun by hand stays open, or commits part of its work, when an exception or an early return skips its commit or rollback.';

    private const BEHIND_ADVICE = 'Use QueryUtils::inTransaction(), so the transaction nests inside a caller\'s.';

    private const BEHIND_TIP = 'The database layer can\'t see it: a BEGIN or LOCK TABLES commits the caller\'s open transaction, and a COMMIT or ROLLBACK ends it while the caller still thinks it is open.';

    /**
     * The names the SQL entry points give their SQL parameter, for calls that
     * pass it by name.
     */
    private const SQL_PARAMETERS = [
        'statement' => true,
        'sqlStatement' => true,
        'sql' => true,
        'query' => true,
    ];

    /** Classes that implement transactions. */
    private const EXEMPT_CLASSES = [
        \ADODB_mysqli_log::class => true,
        QueryUtils::class => true,
    ];

    /**
     * ADODB's transaction methods, by lowercased name: distinctive enough to
     * match on any receiver.
     */
    private const ADODB_METHODS = [
        'begintrans' => 'BeginTrans',
        'committrans' => 'CommitTrans',
        'rollbacktrans' => 'RollbackTrans',
        'starttrans' => 'StartTrans',
        'completetrans' => 'CompleteTrans',
        'failtrans' => 'FailTrans',
        'rowlock' => 'RowLock',
        'settransactionmode' => 'SetTransactionMode',
    ];

    /** mysqli methods distinctive enough to match on any receiver. */
    private const MYSQLI_METHODS = [
        'begin_transaction' => 'begin_transaction',
        'autocommit' => 'autocommit',
        'savepoint' => 'savepoint',
        'release_savepoint' => 'release_savepoint',
    ];

    /** mysqli methods matched only on a mysqli receiver: DBAL has its own commit() and rollBack(). */
    private const MYSQLI_ONLY_METHODS = [
        'commit' => 'commit',
        'rollback' => 'rollback',
    ];

    /** The old wrapper functions, by lowercased name. */
    private const FUNCTIONS = [
        'sqlbegintrans' => 'sqlBeginTrans',
        'sqlcommittrans' => 'sqlCommitTrans',
        'sqlrollbacktrans' => 'sqlRollbackTrans',
    ];

    /** mysqli's transaction functions, by lowercased name. */
    private const MYSQLI_FUNCTIONS = [
        'mysqli_begin_transaction' => 'mysqli_begin_transaction',
        'mysqli_commit' => 'mysqli_commit',
        'mysqli_rollback' => 'mysqli_rollback',
        'mysqli_autocommit' => 'mysqli_autocommit',
        'mysqli_savepoint' => 'mysqli_savepoint',
        'mysqli_release_savepoint' => 'mysqli_release_savepoint',
    ];

    /** QueryUtils's old one-call wrappers, by lowercased name. */
    private const QUERY_UTILS_METHODS = [
        'starttransaction' => 'startTransaction',
        'committransaction' => 'commitTransaction',
        'rollbacktransaction' => 'rollbackTransaction',
    ];

    /**
     * Methods, other than the SqlSinkResolver ones, whose first argument is
     * SQL: ADODB's, mysqli's and DBAL's.
     */
    private const QUERY_METHODS = [
        'execute' => true,
        'executenolog' => true,
        'getall' => true,
        'getone' => true,
        'getrow' => true,
        'query' => true,
        'real_query' => true,
        'multi_query' => true,
        'executestatement' => true,
        'executequery' => true,
    ];

    /** Functions whose second argument is SQL (the first is the connection). */
    private const QUERY_FUNCTIONS = [
        'mysqli_query' => true,
        'mysqli_real_query' => true,
        'mysqli_multi_query' => true,
    ];

    /**
     * Statements that start or end a transaction, or commit it implicitly. A
     * BEGIN is a transaction when only ordinary comments come before its
     * semicolon or the end: BEGIN ... END is a compound statement, and an
     * executable comment after BEGIN runs, so it can make one.
     */
    private const STATEMENT_PATTERN = '/^\s*('
        . 'BEGIN(?:(?:\s|(?>\/\*(?!M?!)[\s\S]*?\*\/)|(?:--(?=\s)|#)[^\n]*)+WORK)?(?=(?:\s|(?>\/\*(?!M?!)[\s\S]*?\*\/)|(?:--(?=\s)|#)[^\n]*)*(?:;|$))'
        . '|START\s+TRANSACTION\b'
        . '|COMMIT\b'
        . '|ROLLBACK\b'
        . '|SAVEPOINT\b'
        . '|RELEASE\s+SAVEPOINT\b'
        . '|SET\s+(?:(?:SESSION|LOCAL|GLOBAL)\s+|@@(?:SESSION\.|LOCAL\.|GLOBAL\.)?)?AUTOCOMMIT\b'
        . '|SET\s+(?:(?:SESSION|GLOBAL)\s+)?TRANSACTION\b'
        . '|LOCK\s+TABLES?\b'
        . '|UNLOCK\s+TABLES?\b'
        . '|XA\s'
        . ')/i';

    public function __construct(private SqlSinkResolver $sinks)
    {
    }

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    /**
     * @param CallLike $node
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $class = $scope->getClassReflection()?->getName();
        if ($class !== null && isset(self::EXEMPT_CLASSES[$class])) {
            return [];
        }

        $call = $this->byHandCall($node, $scope);
        if ($call !== null) {
            return [self::error(
                sprintf('%s() starts or ends a transaction level by hand. %s', $call, self::BY_HAND_ADVICE),
                self::BY_HAND_TIP
            )];
        }

        $call = $this->mysqliCall($node, $scope);
        if ($call !== null) {
            return [self::error(
                sprintf('%s() controls the transaction behind the database layer. %s', $call, self::BEHIND_ADVICE),
                self::BEHIND_TIP
            )];
        }

        $statement = $this->transactionStatement($node, $scope);
        if ($statement !== null) {
            return [self::error(
                sprintf(
                    'A %s statement sent as a query controls the transaction behind the database layer. %s',
                    strtoupper(preg_replace('/\s+/', ' ', $statement) ?? $statement),
                    self::BEHIND_ADVICE
                ),
                self::BEHIND_TIP
            )];
        }

        return [];
    }

    /**
     * The database-layer transaction method or function $node calls, if it calls one.
     */
    private function byHandCall(Node $node, Scope $scope): ?string
    {
        if ($node instanceof MethodCall && $node->name instanceof Identifier) {
            return self::ADODB_METHODS[$node->name->toLowerString()] ?? null;
        }

        if ($node instanceof FuncCall && $node->name instanceof Name) {
            return self::FUNCTIONS[strtolower($node->name->getLast())] ?? null;
        }

        if ($node instanceof StaticCall && $node->class instanceof Name && $node->name instanceof Identifier) {
            if ($scope->resolveName($node->class) !== QueryUtils::class) {
                return null;
            }
            $method = self::QUERY_UTILS_METHODS[$node->name->toLowerString()] ?? null;
            return $method === null ? null : 'QueryUtils::' . $method;
        }

        return null;
    }

    /**
     * The mysqli transaction method or function $node calls, if it calls one.
     */
    private function mysqliCall(Node $node, Scope $scope): ?string
    {
        if ($node instanceof MethodCall && $node->name instanceof Identifier) {
            $method = $node->name->toLowerString();
            if (isset(self::MYSQLI_ONLY_METHODS[$method])) {
                $mysqli = (new ObjectType(\mysqli::class))->isSuperTypeOf($scope->getType($node->var))->yes();
                return $mysqli ? self::MYSQLI_ONLY_METHODS[$method] : null;
            }
            return self::MYSQLI_METHODS[$method] ?? null;
        }

        if ($node instanceof FuncCall && $node->name instanceof Name) {
            return self::MYSQLI_FUNCTIONS[strtolower($node->name->getLast())] ?? null;
        }

        return null;
    }

    /**
     * The transaction statement $node sends as a query, if it sends one.
     */
    private function transactionStatement(CallLike $node, Scope $scope): ?string
    {
        $sql = $this->sqlArgument($node);
        if ($sql === null) {
            return null;
        }
        foreach ($this->leadingStrings($sql, $scope) as $leading) {
            if (preg_match(self::STATEMENT_PATTERN, self::withoutLeadingComments($leading), $matches) === 1) {
                return trim(preg_replace('#\s*(?:/\*[\s\S]*?\*/|(?:--(?=\s)|\#)[^\n]*)\s*#', ' ', rtrim($matches[1], " \t\n\r;")) ?? $matches[1]);
            }
        }

        return null;
    }

    /**
     * The argument $node passes its SQL in, if it is a call that runs SQL.
     */
    private function sqlArgument(CallLike $node): ?Expr
    {
        if ($node->isFirstClassCallable()) {
            return null;
        }
        $index = null;
        if ($this->sinks->isSink($node)) {
            $index = 0;
        } elseif ($node instanceof MethodCall && $node->name instanceof Identifier) {
            $index = isset(self::QUERY_METHODS[$node->name->toLowerString()]) ? 0 : null;
        } elseif ($node instanceof FuncCall && $node->name instanceof Name) {
            $index = isset(self::QUERY_FUNCTIONS[strtolower($node->name->getLast())]) ? 1 : null;
        }
        if ($index === null) {
            return null;
        }
        $args = $node->getArgs();
        foreach ($args as $arg) {
            if ($arg->name !== null && isset(self::SQL_PARAMETERS[$arg->name->toString()])) {
                return $arg->value;
            }
        }
        // Named arguments follow the positional ones, so a named one here is
        // some other parameter.
        $arg = $args[$index] ?? null;

        return $arg instanceof Arg && $arg->name === null ? $arg->value : null;
    }

    /**
     * $sql without the whitespace and comments before its first keyword. An
     * executable comment (slash-star-bang, or MariaDB's slash-star-M-bang,
     * with an optional version) runs, so its contents stay in its place.
     */
    private static function withoutLeadingComments(string $sql): string
    {
        while (true) {
            $sql = ltrim($sql);
            if (preg_match('#^/\*M?!\d*#', $sql, $marker) === 1) {
                $start = strlen($marker[0]);
                $end = strpos($sql, '*/', $start);
                if ($end === false) {
                    return $sql;
                }
                $sql = substr($sql, $start, $end - $start) . ' ' . substr($sql, $end + 2);
            } elseif (str_starts_with($sql, '/*')) {
                $end = strpos($sql, '*/', 2);
                if ($end === false) {
                    return $sql;
                }
                $sql = substr($sql, $end + 2);
            } elseif (preg_match('/^(?:#|--(?:\s|$))/', $sql) === 1) {
                $end = strpos($sql, "\n");
                if ($end === false) {
                    return '';
                }
                $sql = substr($sql, $end + 1);
            } else {
                return $sql;
            }
        }
    }

    /**
     * What the SQL can start with: each value of a constant string, or the
     * literal a concatenation starts with.
     *
     * @return list<string>
     */
    private function leadingStrings(Expr $sql, Scope $scope): array
    {
        $values = [];
        foreach ($scope->getType($sql)->getConstantStrings() as $constant) {
            $values[] = $constant->getValue();
        }
        if ($values !== []) {
            return $values;
        }
        while ($sql instanceof Concat) {
            $sql = $sql->left;
        }

        return $sql instanceof String_ ? [$sql->value] : [];
    }

    private static function error(string $message, string $tip): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)
            ->identifier(self::IDENTIFIER)
            ->tip($tip)
            ->build();
    }
}
