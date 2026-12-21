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

namespace OpenEMR\EventCatalog;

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
     * Paths never scanned: third-party, tests (core's and each module's), built assets,
     * and generated FHIR/QDM model classes (thousands of files with no events).
     */
    public const EXCLUDED_PATHS = '#^(\.phpstan/|vendor/|tests/|interface/modules/.+/tests/|tools/|node_modules/|public/assets/|src/FHIR/R4/|src/Cqm/Qdm/|gacl/|interface/modules/zend_modules/vendor/)#';

    /**
     * The longest chain of interfaces and traits followed for constants (guards against cycles).
     */
    private const MAX_CONSTANT_DEPTH = 20;

    /** @var list<string> files that could not be parsed */
    private array $skipped = [];

    /** @var list<array{fqcn: string, kept: string, dropped: string}> classes declared in more than one file */
    private array $duplicates = [];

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
        $this->duplicates = [];
        $classes = [];
        $dispatches = [];
        $listeners = [];
        foreach ($files as $path => $code) {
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
                $earlier = $classes[$class->fqcn] ?? null;
                if ($earlier !== null) {
                    $this->duplicates[] = ['fqcn' => $class->fqcn, 'kept' => $class->site->file, 'dropped' => $earlier->site->file];
                }
                $classes[$class->fqcn] = $class;
            }
            array_push($dispatches, ...$visitor->dispatches);
            array_push($listeners, ...$visitor->listeners);
        }
        return new EventCatalog(self::withAdoptedConstants($classes), $dispatches, $listeners);
    }

    /**
     * Give each class the public constants it gets from the interfaces it implements and
     * the traits it uses, so a listener can find them under the class. A constant the class
     * declares itself wins. Constants from a parent class are not copied: the catalog
     * follows the parent chain for those.
     *
     * @param array<string, ClassInfo> $classes
     * @return array<string, ClassInfo>
     */
    private static function withAdoptedConstants(array $classes): array
    {
        $result = [];
        foreach ($classes as $fqcn => $class) {
            $adopted = self::adoptedConstants($classes, [...$class->interfaces, ...$class->traits], 0);
            $result[$fqcn] = $adopted === [] ? $class : $class->withConstants($class->constants + $adopted);
        }
        return $result;
    }

    /**
     * The constants the named interfaces and traits declare, and those they in turn
     * extend or use. Names that weren't parsed, such as vendor interfaces, add nothing.
     *
     * @param array<string, ClassInfo> $classes
     * @param list<string>             $names
     * @return array<string, string>
     */
    private static function adoptedConstants(array $classes, array $names, int $depth): array
    {
        if ($depth >= self::MAX_CONSTANT_DEPTH) {
            return [];
        }
        $constants = [];
        foreach ($names as $name) {
            $source = $classes[$name] ?? null;
            if ($source === null) {
                continue;
            }
            $constants += $source->constants;
            $constants += self::adoptedConstants($classes, [...$source->interfaces, ...$source->traits], $depth + 1);
        }
        return $constants;
    }

    /**
     * Classes the last extract() found declared in more than one file. The file read
     * last is the one kept.
     *
     * @return list<array{fqcn: string, kept: string, dropped: string}>
     */
    public function duplicates(): array
    {
        return $this->duplicates;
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
