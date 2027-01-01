<?php

/**
 * Builds CurrentRequest bag reads, and their imports, for the Rector rules that emit them
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Rector\Rules;

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeFinder;
use Rector\Rector\AbstractRector;
use Rector\StaticTypeMapper\ValueObject\Type\AliasedObjectType;
use Rector\StaticTypeMapper\ValueObject\Type\FullyQualifiedObjectType;

/**
 * @phpstan-require-extends AbstractRector
 */
trait InputBagReads
{
    private function inputStringCall(string $method, string $bag, Expr $key): StaticCall
    {
        $bagFetch = $this->bagFetch($bag);
        $this->queueImport(InputString::class);
        return new StaticCall(new Name('InputString'), $method, [new Arg($bagFetch), new Arg($key)]);
    }

    private function bagFetch(string $bag): PropertyFetch
    {
        $this->queueImport(CurrentRequest::class);
        return new PropertyFetch(new StaticCall(new Name('CurrentRequest'), 'get'), $bag);
    }

    /**
     * Whether the rewrite can name $className by its short name: the file
     * declares no class-like with that name, no import binds the name to
     * another class, and the file does not import the class under an alias,
     * which would leave the short name unbound.
     *
     * @param class-string $className
     */
    private function shortNameIsFree(string $className): bool
    {
        $fileNode = $this->getFile()->getFileNode();
        if ($fileNode === null) {
            return false;
        }
        // With several namespace blocks Rector reports only the root's imports,
        // so the checks below could not see them all.
        if ($fileNode->isNamespaced() && !$fileNode->getNamespace() instanceof Namespace_) {
            return false;
        }
        $wanted = new FullyQualifiedObjectType($className);
        // PHP rejects a conflicting declaration anywhere in the file, even in
        // an if block or a function body that never runs.
        $declared = (new NodeFinder())->findFirst(
            $fileNode->stmts,
            static fn (Node $node): bool => $node instanceof ClassLike
                && $node->name instanceof Identifier
                && strcasecmp($node->name->toString(), $wanted->getShortName()) === 0,
        );
        if ($declared !== null) {
            return false;
        }
        foreach ($fileNode->resolveUsedImportTypes() as $import) {
            $importedClass = $import instanceof AliasedObjectType
                ? $import->getFullyQualifiedName()
                : $import->getClassName();
            $sameClass = strcasecmp($importedClass, $className) === 0;
            $sameShortName = strcasecmp($import->getShortName(), $wanted->getShortName()) === 0;
            if ($sameClass !== $sameShortName) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param class-string $className
     */
    private function queueImport(string $className): void
    {
        $fileNode = $this->getFile()->getFileNode();
        $type = new FullyQualifiedObjectType($className);
        if ($fileNode === null || $fileNode->hasImport($type)) {
            return;
        }
        $fileNode->getPendingImports()->addUseImport($type);
    }
}
