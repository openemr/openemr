<?php

/**
 * Custom PHPStan Rule to require declare(strict_types=1)
 *
 * Reports every analyzed PHP file whose first statement is not
 * declare(strict_types=1). The baseline holds the files that predated the
 * rule, so in practice it fails new files only.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\InlineHTML;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @implements Rule<FileNode>
 */
class RequireStrictTypesRule implements Rule
{
    public function getNodeType(): string
    {
        return FileNode::class;
    }

    /**
     * @param FileNode $node
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (self::declaresStrictTypes($node->getNodes())) {
            return [];
        }

        return [
            RuleErrorBuilder::message('File does not start with declare(strict_types=1).')
                ->identifier('openemr.strictTypesMissing')
                ->line(1)
                ->tip('Add declare(strict_types=1); after the file header docblock. Do not add it to an existing file as part of an unrelated change: it changes how every call in the file coerces scalars.')
                ->build(),
        ];
    }

    /**
     * PHP accepts strict_types only as the file's first statement. The parser
     * returns a shebang line as inline HTML, which PHP itself skips, so a
     * leading shebang does not count as the first statement.
     *
     * @param Node[] $stmts
     */
    private static function declaresStrictTypes(array $stmts): bool
    {
        $first = $stmts[0] ?? null;
        if ($first instanceof InlineHTML && str_starts_with($first->value, '#!')) {
            $first = $stmts[1] ?? null;
        }
        if (!$first instanceof Declare_) {
            return false;
        }
        foreach ($first->declares as $declare) {
            if ($declare->key->toLowerString() === 'strict_types') {
                return $declare->value instanceof Int_ && $declare->value->value === 1;
            }
        }
        return false;
    }
}
