<?php

/**
 * Finds the nowdocs tagged SQL in a PHP file
 *
 * Only nowdocs qualify: PHP never interpolates them, so the body is the whole
 * statement that runs. Heredocs, quoted strings, and concatenations can hold
 * fragments or PHP variables, which no SQL formatter can parse.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\SqlLint;

use PhpParser\Node;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\Token;

final readonly class NowdocFinder
{
    public const LABEL = 'SQL';

    private Parser $parser;

    public function __construct()
    {
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
    }

    /**
     * @return list<SqlNowdoc> in source order
     *
     * @throws \PhpParser\Error when the source is not valid PHP
     */
    public function find(string $source): array
    {
        $ast = $this->parser->parse($source) ?? [];
        $tokens = $this->parser->getTokens();
        $nodes = (new NodeFinder())->find($ast, static fn(Node $node): bool => $node instanceof String_
            && $node->getAttribute('kind') === String_::KIND_NOWDOC
            && $node->getAttribute('docLabel') === self::LABEL);

        $nowdocs = [];
        foreach ($nodes as $node) {
            $nowdoc = $node instanceof String_ ? $this->locate($node, $tokens) : null;
            if ($nowdoc instanceof SqlNowdoc) {
                $nowdocs[] = $nowdoc;
            }
        }
        // The tree is not always in source order: an anonymous class's body comes
        // before its constructor arguments.
        usort($nowdocs, static fn(SqlNowdoc $a, SqlNowdoc $b): int => $a->bodyStart <=> $b->bodyStart);
        return $nowdocs;
    }

    /**
     * The opening token runs through the newline after the label, and the closing
     * token starts with the closing marker's indentation, so the body lies between
     * them less the newline that ends its last line.
     *
     * @param array<Token> $tokens
     */
    private function locate(String_ $node, array $tokens): ?SqlNowdoc
    {
        $open = $tokens[$node->getStartTokenPos()] ?? null;
        $close = $tokens[$node->getEndTokenPos()] ?? null;
        $indentation = $node->getAttribute('docIndentation');
        if (!$open instanceof Token || !$close instanceof Token || !is_string($indentation)) {
            throw new \LogicException('The parser did not record the nowdoc position.');
        }
        $bodyStart = $open->pos + strlen($open->text);
        $bodyLength = $close->pos - 1 - $bodyStart;
        // Skip nowdocs with no SQL: sqruff would format blank lines to nothing,
        // which leaves no body to find again.
        if ($bodyLength <= 0 || trim($node->value) === '') {
            return null;
        }
        return new SqlNowdoc($node->value, $open->line + 1, $indentation, $bodyStart, $bodyLength);
    }
}
