<?php

/**
 * Rector rule to remove docblock summaries that carry no information
 *
 * A summary such as `[updatePatientImportStatus description]`, `Description of
 * Foo`, `Constructor`, or `Forward a fax` above `forwardFax()` only repeats the
 * declaration or a code generator's placeholder. This rule removes the summary,
 * and the whole docblock when no tags remain.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Rector\Rules;

use PhpParser\Comment;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use Rector\Rector\AbstractRector;
use Symplify\RuleDocGenerator\ValueObject\CodeSample\CodeSample;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;

/**
 * @see \OpenEMR\Rector\Rules\RemoveUselessDocblockSummaryRectorTest
 */
class RemoveUselessDocblockSummaryRector extends AbstractRector
{
    private const PLACEHOLDER_PATTERN = '/^\[[^\]]*\bdescription\]$/i';
    private const STOCK_PATTERN = '/^(?:Description of\b.*|Auto-?generated\b.*)$/i';
    private const CONSTRUCTOR_PATTERN = '/^(?:(?:Default |Class )?constructor)(?: (?:for|of) [\w\\\\]+)?\.?$/i';

    /** Words that add nothing when a summary is compared with the declaration's name. */
    private const FILLER_WORDS = [
        'a', 'an', 'the', 'of', 'for', 'to', 'this', 'that', 'is', 'function', 'method', 'class',
        'get', 'gets', 'test', 'tests',
    ];

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            'Remove docblock summaries that only repeat the declaration or a generator placeholder',
            [
                new CodeSample(
                    <<<'CODE_SAMPLE'
/**
 * [save description]
 *
 * @param string $status The new status
 */
function save($status)
{
}
CODE_SAMPLE
                    ,
                    <<<'CODE_SAMPLE'
/**
 * @param string $status The new status
 */
function save($status)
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
        return [ClassLike::class, ClassMethod::class, Function_::class];
    }

    /**
     * @param ClassLike|ClassMethod|Function_ $node
     */
    public function refactor(Node $node): ?Node
    {
        $doc = $node->getDocComment();
        if (!$doc instanceof Doc || $node->name === null) {
            return null;
        }

        $lines = explode("\n", $doc->getText());
        if (count($lines) < 3) {
            return null;
        }

        // Body lines sit between the opening and closing lines; strip the leading star.
        $body = [];
        for ($i = 1, $last = count($lines) - 1; $i < $last; $i++) {
            $body[] = preg_replace('/^\s*\*\s?/', '', $lines[$i]) ?? '';
        }

        $summaryEnd = 0;
        while ($summaryEnd < count($body) && trim($body[$summaryEnd]) !== '' && !str_starts_with(ltrim($body[$summaryEnd]), '@')) {
            $summaryEnd++;
        }
        if ($summaryEnd === 0) {
            return null;
        }

        $summary = trim(implode(' ', array_slice($body, 0, $summaryEnd)));
        if (!$this->isUseless($summary, $node->name->toString())) {
            return null;
        }

        // Drop the summary and the blank line that separated it from the tags.
        $rest = array_slice($body, $summaryEnd);
        while ($rest !== [] && trim($rest[0]) === '') {
            array_shift($rest);
        }

        $comments = array_values(array_filter(
            $node->getComments(),
            static fn(Comment $comment): bool => $comment !== $doc
        ));
        if ($rest !== []) {
            $indent = preg_match('/^(\s*)\*/', $lines[1], $m) === 1 ? $m[1] : ' ';
            $text = $lines[0] . "\n";
            foreach ($rest as $line) {
                $text .= rtrim($indent . '* ' . $line) . "\n";
            }
            $text .= $lines[count($lines) - 1];
            $comments[] = new Doc($text, $doc->getStartLine(), $doc->getStartFilePos(), $doc->getStartTokenPos());
        }

        $node->setAttribute('comments', $comments);
        return $node;
    }

    private function isUseless(string $summary, string $name): bool
    {
        $summary = rtrim($summary, '.:');
        if (preg_match(self::PLACEHOLDER_PATTERN, $summary) === 1 || preg_match(self::STOCK_PATTERN, $summary) === 1) {
            return true;
        }
        if (strtolower($name) === '__construct' && preg_match(self::CONSTRUCTOR_PATTERN, $summary) === 1) {
            return true;
        }

        $summaryWords = $this->words($summary);
        $nameWords = $this->words($name);
        return $summaryWords !== [] && $nameWords !== [] && $summaryWords === $nameWords;
    }

    /**
     * @return list<string> sorted unique words, without filler
     */
    private function words(string $text): array
    {
        $spaced = preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $text) ?? $text;
        $spaced = strtolower(preg_replace('/[^A-Za-z0-9]+/', ' ', $spaced) ?? $spaced);
        $words = array_diff(array_filter(explode(' ', $spaced)), self::FILLER_WORDS);
        sort($words);
        return array_values(array_unique($words));
    }
}
