<?php

/**
 * Custom PHPStan Rule to forbid defining new functions in the global namespace
 *
 * @package   OpenEMR
 * @author    Eric Stern <erics@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @implements Rule<Function_>
 */
class ForbiddenGlobalNamespaceRule implements Rule
{
    public function getNodeType(): string
    {
        return Function_::class;
    }

    /**
     * @param Function_ $node
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $ns = $scope->getNamespace();
        if ($ns !== null) {
            // Not in global namespace, this is permitted.
            return [];
        }

        // This is a bit fragile - trim the leading app root plus trailing
        // slash from the file being examined, then check if it's in the
        // autoload.files path in composer.json.
        $composer = file_get_contents('composer.json');
        if ($composer === false) {
            return [];
        }
        /** @var array{autoload?: array{files?: list<string>}} $parsed */
        $parsed = json_decode($composer, true);
        $allowed = $parsed['autoload']['files'] ?? [];

        $appRoot = getcwd();
        if ($appRoot === false) {
            return [];
        }
        $definingFileAbs = str_replace('\\', '/', $scope->getFile());
        $definingFile = substr($definingFileAbs, strlen(str_replace('\\', '/', $appRoot)) + 1);

        if (in_array($definingFile, $allowed, true)) {
            return [];
        }

        // Everything else past this point is forbidden: globally-namespaced
        // function outside of the autoload path.

        $functionName = $node->name->toString();

        $message = sprintf(
            'Function %s may not be defined in the global namespace.',
            $functionName,
        );
        $closureTip = sprintf(
            'Try a closure, like $%s = function () { ... }',
            $functionName,
        );
        $ooTip = 'A static method in an auto-loaded class works too';
        $includeTip = 'If this MUST be a global function, use `library/global_functions.inc.php` as a last resort.';
        return [
            RuleErrorBuilder::message($message)
                ->identifier('openemr.noGlobalNsFunctions')
                ->addTip($closureTip)
                ->addTip($ooTip)
                ->addTip($includeTip)
                ->build(),
        ];
    }
}
