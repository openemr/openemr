<?php

/**
 * Parses PHP source into an EventCatalog of event classes, dispatch calls, and listeners
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\EventCatalog;

use PhpParser\Error as ParseError;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

final class EventCatalogExtractor
{
    /**
     * Paths never scanned: third-party, tests, built assets, and generated
     * FHIR/QDM model classes (thousands of files with no events).
     */
    public const EXCLUDED_PATHS = '#^(vendor/|tests/|node_modules/|public/assets/|src/FHIR/R4/|src/Cqm/Qdm/|gacl/|interface/modules/zend_modules/vendor/)#';

    /** @var list<string> files that could not be parsed */
    private array $skipped = [];

    private readonly Parser $parser;

    /**
     * @param ?Parser $parser defaults to a parser for the running PHP version
     */
    public function __construct(
        ?Parser $parser = null,
        private readonly Standard $printer = new Standard(),
        private readonly NodeFinder $finder = new NodeFinder(),
    ) {
        $this->parser = $parser ?? (new ParserFactory())->createForHostVersion();
    }

    /**
     * Whether a project-relative path is one the catalog scans.
     */
    public static function wantsPath(string $path): bool
    {
        return str_ends_with($path, '.php') && preg_match(self::EXCLUDED_PATHS, $path) !== 1;
    }

    /**
     * @param iterable<string, string> $files project-relative path => PHP source
     */
    public function extract(iterable $files): EventCatalog
    {
        $this->skipped = [];
        $classes = [];
        $dispatches = [];
        $listeners = [];
        foreach ($files as $path => $code) {
            // Cheap pre-filter: a file with neither word can hold no event class, dispatch, or listener.
            if (!str_contains($code, 'Event') && !str_contains($code, 'dispatch')) {
                continue;
            }
            try {
                $ast = $this->parser->parse($code) ?? [];
            } catch (ParseError) {
                $this->skipped[] = $path;
                continue;
            }
            // Resolve names in a pass of their own: NameResolver rewrites a call's
            // arguments only when it reaches them, after the visitor has seen the call.
            $ast = (new NodeTraverser(new NameResolver()))->traverse($ast);
            $visitor = new CatalogVisitor($path, $this->printer, $this->finder);
            (new NodeTraverser($visitor))->traverse($ast);
            foreach ($visitor->classes as $class) {
                $classes[$class->fqcn] = $class;
            }
            array_push($dispatches, ...$visitor->dispatches);
            array_push($listeners, ...$visitor->listeners);
        }
        return new EventCatalog($classes, $dispatches, $listeners);
    }

    /**
     * Files the last extract() could not parse.
     *
     * @return list<string>
     */
    public function skipped(): array
    {
        return $this->skipped;
    }
}
