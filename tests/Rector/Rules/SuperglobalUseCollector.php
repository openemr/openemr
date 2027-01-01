<?php

/**
 * Finds how a file uses the request superglobals
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Rector\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Cast;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Unset_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

final class SuperglobalUseCollector extends NodeVisitorAbstract
{
    /**
     * Functions that take an array, besides the array_* ones, so a key passed to one may hold an array
     */
    private const ARRAY_FUNCTIONS = [
        'count',
        'implode',
        'in_array',
        'is_array',
        'join',
        'sizeof',
    ];

    /** @var list<Node> */
    private array $ancestors = [];

    /** @var list<SuperglobalUse> */
    private array $uses = [];

    /**
     * @param list<string> $superglobals Names without the dollar sign
     * @param \Closure(CallLike, Arg): bool $takesReference Whether the call takes that argument by reference
     */
    private function __construct(
        private readonly array $superglobals,
        private readonly \Closure $takesReference,
    ) {
    }

    /**
     * @param array<Stmt> $stmts
     * @param list<string> $superglobals Names without the dollar sign
     * @param \Closure(CallLike, Arg): bool $takesReference Whether the call takes that argument by reference
     * @return list<SuperglobalUse>
     */
    public static function collect(array $stmts, array $superglobals, \Closure $takesReference): array
    {
        $collector = new self($superglobals, $takesReference);
        (new NodeTraverser($collector))->traverse($stmts);
        return $collector->uses;
    }

    public function enterNode(Node $node): null
    {
        if ($node instanceof Variable && is_string($node->name) && in_array($node->name, $this->superglobals, true)) {
            $this->uses[] = $this->classify($node, $node->name);
        }
        $this->ancestors[] = $node;
        return null;
    }

    public function leaveNode(Node $node): null
    {
        array_pop($this->ancestors);
        return null;
    }

    private function classify(Variable $variable, string $superglobal): SuperglobalUse
    {
        $node = $variable;
        $first = null;
        $depth = 0;
        $position = count($this->ancestors) - 1;
        while (($parent = $this->ancestors[$position] ?? null) instanceof ArrayDimFetch && $parent->var === $node) {
            $first ??= $parent;
            $node = $parent;
            $depth++;
            $position--;
        }

        $key = $first?->dim instanceof String_ ? $first->dim->value : null;
        $isWrite = $this->isWrite($node, $parent, $position);
        $isArray = $depth > 1 || $this->isArrayUse($node, $parent, $position);
        $isPlainRead = $depth === 1
            && $key !== null
            && !$isWrite
            && !$isArray
            && !$parent instanceof InterpolatedString
            && !$this->isInFunctionOrClass();

        return new SuperglobalUse($superglobal, $key, $isPlainRead ? $first : null, $isWrite, $isArray);
    }

    private function isWrite(Expr $node, ?Node $parent, int $position): bool
    {
        $call = $this->ancestors[$position - 1] ?? null;
        return match (true) {
            $parent instanceof Assign, $parent instanceof AssignOp => $parent->var === $node,
            $parent instanceof AssignRef,
            $parent instanceof PostDec,
            $parent instanceof PostInc,
            $parent instanceof PreDec,
            $parent instanceof PreInc,
            $parent instanceof Unset_ => true,
            $parent instanceof Foreach_ => $parent->expr !== $node || $parent->byRef,
            $parent instanceof Arg => $call instanceof CallLike && ($this->takesReference)($call, $parent),
            $parent instanceof ArrayItem => $parent->byRef || $this->isDestructuringTarget($position),
            default => false,
        };
    }

    /**
     * Whether the array item at $position is assigned to, as in `[$_GET['a']] = $x`.
     */
    private function isDestructuringTarget(int $position): bool
    {
        $array = $this->ancestors[$position - 1] ?? null;
        $outer = $this->ancestors[$position - 2] ?? null;
        return $array instanceof List_
            || ($outer instanceof Assign && $outer->var === $array)
            || ($outer instanceof Foreach_ && $outer->valueVar === $array);
    }

    private function isArrayUse(Expr $node, ?Node $parent, int $position): bool
    {
        if ($parent instanceof Cast\Array_ || ($parent instanceof Foreach_ && $parent->expr === $node)) {
            return true;
        }
        if (($parent instanceof Arg || $parent instanceof ArrayItem) && $parent->unpack) {
            return true;
        }
        if ($this->isPairedWithArray($parent)) {
            return true;
        }
        $call = $this->ancestors[$position - 1] ?? null;
        if (!$parent instanceof Arg || !$call instanceof FuncCall || !$call->name instanceof Name) {
            return false;
        }
        $function = $call->name->toLowerString();
        return str_starts_with($function, 'array_') || in_array($function, self::ARRAY_FUNCTIONS, true);
    }

    /**
     * Whether an array literal is the other choice or operand, as in
     * `$_POST['ids'] ?? []`, `isset(...) ? $_POST['ids'] : []` or `$_POST['ids'] === []`.
     */
    private function isPairedWithArray(?Node $parent): bool
    {
        return match (true) {
            $parent instanceof BinaryOp => $parent->left instanceof Array_ || $parent->right instanceof Array_,
            $parent instanceof Ternary => $parent->if instanceof Array_ || $parent->else instanceof Array_,
            default => false,
        };
    }

    private function isInFunctionOrClass(): bool
    {
        return array_any(
            $this->ancestors,
            static fn (Node $node): bool => $node instanceof Function_ || $node instanceof ClassLike,
        );
    }
}
