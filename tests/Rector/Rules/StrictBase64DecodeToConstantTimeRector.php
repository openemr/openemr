<?php

/**
 * Rector rule to replace strict base64_decode() with ParagonIE Base64::decode()
 * where the caller's handling of a false result carries over unchanged
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Rector\Rules;

use ParagonIE\ConstantTime\Base64;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ClosureUse;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\StaticVar;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Finally_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Static_;
use PhpParser\Node\Stmt\TryCatch;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPUnit\Framework\Assert;
use Rector\NodeTypeResolver\Node\AttributeKey;
use Rector\PhpParser\Enum\NodeGroup;
use Rector\PhpParser\Node\BetterNodeFinder;
use Rector\Rector\AbstractRector;
use Symplify\RuleDocGenerator\ValueObject\CodeSample\CodeSample;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;

/**
 * Base64::decode($s, true) returns what base64_decode($s, true) returns,
 * except that it throws RangeException where the built-in returns false,
 * and also on whitespace and non-zero trailing bits, which the built-in
 * accepts. So the rule converts a call only where its false result is
 * guarded (the guard becomes the catch) or asserted away. It leaves a
 * (string) cast alone, because the cast turns a failed decode into '', and
 * in a file without strict_types skips an argument that may be null, which
 * the built-in decodes to '' there and Base64::decode() rejects.
 * Files whose input can carry whitespace go in this rule's skip list.
 *
 * @see \OpenEMR\Rector\Rules\StrictBase64DecodeToConstantTimeRectorTest
 */
class StrictBase64DecodeToConstantTimeRector extends AbstractRector
{
    private const BASE64_CLASS = Base64::class;

    private const ASSERTIONS = ['assertIsString', 'assertNotFalse'];

    /**
     * String functions that may appear inside the new try block. None of them
     * throws RangeException, so the catch still sees only the decoder's.
     */
    private const PURE_FUNCTIONS = ['ltrim', 'rtrim', 'str_replace', 'strrev', 'strtr', 'substr', 'trim'];

    public function __construct(
        private readonly BetterNodeFinder $betterNodeFinder,
    ) {
    }

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            'Replace strict base64_decode() with ParagonIE\ConstantTime\Base64::decode(), which throws instead of returning false',
            [
                new CodeSample(
                    <<<'CODE_SAMPLE'
$raw = base64_decode($value, true);
if ($raw === false) {
    return null;
}
CODE_SAMPLE
                    ,
                    <<<'CODE_SAMPLE'
try {
    $raw = \ParagonIE\ConstantTime\Base64::decode($value, true);
} catch (\RangeException) {
    return null;
}
CODE_SAMPLE
                ),
            ]
        );
    }

    /**
     * @return array<class-string<Node>>
     */
    public function getNodeTypes(): array
    {
        return NodeGroup::STMTS_AWARE;
    }

    public function refactor(Node $node): ?Node
    {
        if (!property_exists($node, 'stmts') || !is_array($node->stmts)) {
            return null;
        }

        $changed = false;
        $keys = array_keys($node->stmts);
        foreach ($keys as $index => $key) {
            $stmt = $node->stmts[$key] ?? null;
            $nextKey = $keys[$index + 1] ?? null;
            $next = $nextKey === null ? null : ($node->stmts[$nextKey] ?? null);
            if (!$stmt instanceof Stmt || !$next instanceof Stmt) {
                continue;
            }
            $assign = $this->strictDecodeAssignment($stmt);
            if ($assign === null) {
                continue;
            }
            [$variable, $replace, $wholeRhs] = $assign;

            $catchBody = $this->falseGuardBody($next, $variable);
            if ($catchBody !== null && !$this->mayThrowBesidesDecoder($stmt)) {
                $replace();
                $try = new TryCatch(
                    [$stmt],
                    [new Catch_([new FullyQualified('RangeException')], null, $catchBody)],
                );
                $try->setAttribute('comments', $stmt->getComments());
                $stmt->setAttribute('comments', []);
                $node->stmts[$key] = $try;
                unset($node->stmts[$nextKey]);
                $changed = true;
                continue;
            }

            if ($wholeRhs && $this->isTypeAssertion($next, $variable)) {
                $replace();
                unset($node->stmts[$nextKey]);
                $changed = true;
            }
        }

        if (!$changed) {
            return null;
        }

        return $node;
    }

    /**
     * Match `$var = <expr>;` where <expr> is a strict base64_decode() call, or
     * a ternary with that call in one branch and a non-false value in the other.
     *
     * @return array{string, \Closure(): void, bool}|null the variable name, a
     *     callback that swaps in Base64::decode(), and whether the call is the
     *     whole right-hand side
     */
    private function strictDecodeAssignment(Stmt $stmt): ?array
    {
        if (!$stmt instanceof Expression || !$stmt->expr instanceof Assign) {
            return null;
        }
        $assign = $stmt->expr;
        if (!$assign->var instanceof Variable || !is_string($assign->var->name)) {
            return null;
        }
        $name = $assign->var->name;
        $rhs = $assign->expr;
        if ($rhs instanceof FuncCall) {
            $decode = $this->convertCall($rhs);
            return $decode instanceof StaticCall
                ? [$name, static function () use ($assign, $decode): void {
                    $assign->expr = $decode;
                }, true]
                : null;
        }
        if (!$rhs instanceof Ternary || !$rhs->if instanceof Expr) {
            return null;
        }
        $if = $rhs->if instanceof FuncCall ? $this->convertCall($rhs->if) : null;
        if ($if instanceof StaticCall && !$this->mayBeFalse($rhs->else)) {
            return [$name, static function () use ($rhs, $if): void {
                $rhs->if = $if;
            }, false];
        }
        $else = $rhs->else instanceof FuncCall ? $this->convertCall($rhs->else) : null;
        if ($else instanceof StaticCall && !$this->mayBeFalse($rhs->if)) {
            return [$name, static function () use ($rhs, $else): void {
                $rhs->else = $else;
            }, false];
        }

        return null;
    }

    /**
     * The statements of `if ($var === false) { ... }` when the body never
     * falls through and never reads $var, so it can become the catch body.
     *
     * @return list<Stmt>|null
     */
    private function falseGuardBody(Stmt $stmt, string $variable): ?array
    {
        if (
            !$stmt instanceof If_
            || $stmt->elseifs !== []
            || $stmt->else !== null
            || $stmt->getComments() !== []
            || !$this->isFalseCheck($stmt->cond, $variable)
        ) {
            return null;
        }
        $body = array_values($stmt->stmts);
        $last = $body[count($body) - 1] ?? null;
        if (!$this->terminates($last)) {
            return null;
        }
        $reads = $this->betterNodeFinder->findFirst(
            $body,
            fn(Node $found): bool => self::isVariableNamed($found, $variable)
        );

        return $reads === null && !$this->isObservableAfterExit($variable) ? $body : null;
    }

    private function isFalseCheck(Expr $cond, string $variable): bool
    {
        if (!$cond instanceof Identical) {
            return false;
        }
        foreach ([[$cond->left, $cond->right], [$cond->right, $cond->left]] as [$side, $other]) {
            if (
                self::isVariableNamed($side, $variable)
                && $other instanceof ConstFetch
                && $this->isName($other, 'false')
            ) {
                return true;
            }
        }

        return false;
    }

    private function terminates(?Stmt $stmt): bool
    {
        return $stmt instanceof Return_
            || ($stmt instanceof Expression && $stmt->expr instanceof Throw_);
    }

    /**
     * Match `self::assertIsString($var);` and the like, which say only that
     * the decode did not return false.
     */
    private function isTypeAssertion(Stmt $stmt, string $variable): bool
    {
        if (!$stmt instanceof Expression || $stmt->getComments() !== []) {
            return false;
        }
        $call = $stmt->expr;
        if ($call instanceof StaticCall) {
            if (!$call->class instanceof Name || !in_array($call->class->toLowerString(), ['self', 'static'], true)) {
                return false;
            }
        } elseif ($call instanceof MethodCall) {
            if (!$call->var instanceof Variable || !$this->isName($call->var, 'this')) {
                return false;
            }
        } else {
            return false;
        }
        if (!$this->isNames($call->name, self::ASSERTIONS) || $call->isFirstClassCallable()) {
            return false;
        }
        if (!$this->isPhpUnitAssertion($call)) {
            return false;
        }
        $args = $call->getArgs();
        $first = array_shift($args);
        foreach ($args as $extra) {
            if (!$extra->value instanceof String_) {
                return false;
            }
        }

        return $first instanceof Arg && self::isVariableNamed($first->value, $variable);
    }

    /**
     * Whether the called method is PHPUnit's own assertion, not an
     * application method of the same name that could have side effects.
     */
    private function isPhpUnitAssertion(StaticCall|MethodCall $call): bool
    {
        $scope = $call->getAttribute(AttributeKey::SCOPE);
        $class = $scope instanceof Scope ? $scope->getClassReflection() : null;
        $name = $this->getName($call->name);
        if ($class === null || $name === null || !$class->hasNativeMethod($name)) {
            return false;
        }

        return $class->getNativeMethod($name)->getDeclaringClass()->getName() === Assert::class;
    }

    /**
     * PHP variable names are case-sensitive; Rector's isName() is not.
     */
    private static function isVariableNamed(Node $node, string $variable): bool
    {
        return $node instanceof Variable && $node->name === $variable;
    }

    /**
     * Whether code can see the variable after the guard returns or throws: a
     * by-reference parameter, reference assignment or closure use, a global
     * or static declaration, or a read in a finally block. The catch leaves
     * the variable unassigned where the original left it false, so such
     * files keep the original call.
     */
    private function isObservableAfterExit(string $variable): bool
    {
        $found = $this->betterNodeFinder->findFirst(
            $this->getFile()->getNewStmts(),
            fn(Node $node): bool => match (true) {
                $node instanceof Param, $node instanceof ClosureUse => $node->byRef && self::isVariableNamed($node->var, $variable),
                $node instanceof AssignRef => self::isVariableNamed($node->var, $variable) || self::isVariableNamed($node->expr, $variable),
                $node instanceof Global_ => array_any($node->vars, static fn(Expr $var): bool => self::isVariableNamed($var, $variable)),
                $node instanceof Static_ => array_any($node->vars, static fn(StaticVar $var): bool => self::isVariableNamed($var->var, $variable)),
                $node instanceof Finally_ => $this->betterNodeFinder->findFirst($node->stmts, static fn(Node $read): bool => self::isVariableNamed($read, $variable)) !== null,
                default => false,
            }
        );

        return $found !== null;
    }

    /**
     * Whether the expression's type admits false. Unknown types do.
     */
    private function mayBeFalse(Expr $expr): bool
    {
        return !$this->getType($expr)->isSuperTypeOf(new ConstantBooleanType(false))->no();
    }

    /**
     * Whether anything in the assignment other than base64_decode() itself
     * could throw: a call outside PURE_FUNCTIONS, `new`, `throw`, include or
     * eval. The try block wraps the whole statement, so such a throw would
     * land in the catch meant for the decoder.
     */
    private function mayThrowBesidesDecoder(Stmt $stmt): bool
    {
        $found = $this->betterNodeFinder->findFirst(
            $stmt,
            fn(Node $node): bool => match (true) {
                $node instanceof FuncCall => !$this->isName($node, 'base64_decode')
                    && !$this->isNames($node, self::PURE_FUNCTIONS),
                default => $node instanceof CallLike
                    || $node instanceof Throw_
                    || $node instanceof Include_
                    || $node instanceof Eval_,
            }
        );

        return $found !== null;
    }

    private function convertCall(FuncCall $call): ?StaticCall
    {
        $argument = $this->strictDecodeArgument($call);
        if (!$argument instanceof Arg) {
            return null;
        }

        return $this->decodeCall($argument, $call);
    }

    private function decodeCall(Arg $argument, FuncCall $original): StaticCall
    {
        $call = new StaticCall(
            new FullyQualified(self::BASE64_CLASS),
            'decode',
            [new Arg($argument->value), new Arg(new ConstFetch(new Name('true')))],
        );
        $call->setAttribute('comments', $original->getComments());

        return $call;
    }

    /**
     * Under strict_types, base64_decode(null) already throws TypeError, as
     * Base64::decode() does, so only a weak-mode file needs the null check.
     */
    private function declaresStrictTypes(): bool
    {
        foreach ($this->betterNodeFinder->findInstanceOf($this->getFile()->getNewStmts(), Declare_::class) as $stmt) {
            foreach ($stmt->declares as $declare) {
                if (
                    $declare->key->toString() === 'strict_types'
                    && $declare->value instanceof Int_
                    && $declare->value->value === 1
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The encoded-string argument of `base64_decode($s, true)` (positional or
     * named `strict: true`), or null when the call is anything else.
     */
    private function strictDecodeArgument(FuncCall $call): ?Arg
    {
        if (!$this->isName($call, 'base64_decode') || $call->isFirstClassCallable()) {
            return null;
        }
        $args = $call->getArgs();
        if (count($args) !== 2) {
            return null;
        }
        $string = null;
        $strict = null;
        foreach ($args as $position => $arg) {
            if ($arg->unpack || $arg->byRef) {
                return null;
            }
            $name = $arg->name?->toString();
            if ($name === 'string' || ($name === null && $position === 0)) {
                $string = $arg;
            } elseif ($name === 'strict' || ($name === null && $position === 1)) {
                $strict = $arg;
            }
        }
        if (
            !$string instanceof Arg
            || !$strict instanceof Arg
            || !$strict->value instanceof ConstFetch
            || !$this->isName($strict->value, 'true')
        ) {
            return null;
        }
        if (!$this->declaresStrictTypes() && !$this->getType($string->value)->isNull()->no()) {
            return null;
        }

        return $string;
    }
}
