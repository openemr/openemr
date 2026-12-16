<?php

/**
 * Rector rule that adds declare(strict_types=1) to files where it is safe
 *
 * Reuses the check behind Rector's SafeDeclareStrictTypesRector: a file
 * qualifies only when the native type of every call and attribute argument,
 * return value and typed-property assignment already matches its declared
 * type, so PHP has nothing left to coerce. Rector's rule puts the declaration
 * above the file header; this one puts it below, where the repo's files have it.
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
use PhpParser\Node\Stmt\Nop;
use Rector\PhpParser\Node\FileNode;
use Rector\Rector\AbstractRector;
use Rector\TypeDeclaration\NodeAnalyzer\DeclareStrictTypeFinder;
use Rector\TypeDeclaration\NodeAnalyzer\StrictTypeSafetyChecker;
use Symplify\RuleDocGenerator\ValueObject\CodeSample\CodeSample;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;

/**
 * @see \OpenEMR\Rector\Rules\SafeDeclareStrictTypesRectorTest
 */
final class SafeDeclareStrictTypesRector extends AbstractRector
{
    public function __construct(
        private readonly DeclareStrictTypeFinder $declareStrictTypeFinder,
        private readonly StrictTypeSafetyChecker $strictTypeSafetyChecker,
    ) {
    }

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            'Add declare(strict_types=1) after the file header when no call, return or property assignment in the file relies on scalar coercion',
            [
                new CodeSample(
                    <<<'CODE_SAMPLE'
<?php

/**
 * File header
 */

namespace App;

function acceptsInt(int $value): void
{
}
CODE_SAMPLE
                    ,
                    <<<'CODE_SAMPLE'
<?php

/**
 * File header
 */

declare(strict_types=1);

namespace App;

function acceptsInt(int $value): void
{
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
        return [FileNode::class];
    }

    /**
     * @param FileNode $node
     */
    public function refactor(Node $node): ?FileNode
    {
        $first = $node->stmts[0] ?? null;
        if ($first === null || $this->getFile()->containsHTML()) {
            return null;
        }
        if ($this->declareStrictTypeFinder->hasDeclareStrictTypes($node)) {
            return null;
        }
        if (!$this->strictTypeSafetyChecker->isFileStrictTypeSafe($node)) {
            return null;
        }

        // The parser attaches the file header comment to the first statement.
        // Move it to a statement of its own so the declaration prints below
        // it. An empty Nop prints as a blank line.
        $header = [];
        $comments = $first->getComments();
        if ($comments !== []) {
            $first->setAttribute('comments', []);
            $header = [new Nop(['comments' => $comments]), new Nop()];
        }

        $declare = $this->nodeFactory->createDeclaresStrictType();
        $node->stmts = [...$header, $declare, new Nop(), ...$node->stmts];
        return $node;
    }
}
