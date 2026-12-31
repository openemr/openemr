<?php

/**
 * Pins that the patient report checks what a document is before converting it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Documents;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\If_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * custom_report.php renders a whole report on include, so this reads its AST.
 * retrieve_action() with $original_file false converts every page of the file to
 * one image. A PDF whose name lacks .pdf used to reach it.
 */
class CustomReportDocumentTypeTest extends TestCase
{
    private const CUSTOM_REPORT_PATH = __DIR__ . '/../../../../interface/patient_file/report/custom_report.php';

    public function testEveryConversionFollowsATypeCheckOfThatDocument(): void
    {
        $ast = (new ParserFactory())->createForHostVersion()->parse((new Filesystem())->readFile(self::CUSTOM_REPORT_PATH));
        self::assertNotNull($ast);

        $documents = self::lines($ast, static fn(Node $node): bool => $node instanceof New_
            && $node->class instanceof Name && $node->class->toString() === 'Document');
        $checks = self::lines($ast, self::isTypeCheck(...));
        $conversions = self::lines($ast, self::isConversion(...));

        self::assertCount(1, $conversions, 'only the documents branch converts unknown types');
        foreach ($conversions as $conversion) {
            $loaded = max([0, ...array_filter($documents, static fn(int $line): bool => $line < $conversion)]);
            self::assertNotEmpty(
                array_filter($checks, static fn(int $line): bool => $line > $loaded && $line < $conversion),
                sprintf('the conversion on line %d is reachable by a PDF whose name lacks .pdf', $conversion)
            );
        }
    }

    /** A condition that is never true would leave the check in place but skip it for every document. */
    public function testTypeCheckIsSkippedOnlyForNamesThatSettleTheType(): void
    {
        $ast = (new ParserFactory())->createForHostVersion()->parse((new Filesystem())->readFile(self::CUSTOM_REPORT_PATH));
        self::assertNotNull($ast);

        $guards = (new NodeFinder())->find($ast, static fn(Node $node): bool => $node instanceof If_
            && array_filter($node->stmts, static fn(Stmt $stmt): bool => $stmt instanceof Expression && self::isTypeCheck($stmt->expr)) !== []);

        self::assertSame(
            [<<<'PHP'
            !in_array($extension, ['.pdf', '.txt'], true)
            PHP],
            array_map(static fn(Node $guard): string => $guard instanceof If_ ? (new Standard())->prettyPrintExpr($guard->cond) : '', $guards),
        );
    }

    /** zip_content() ignores failures, and a file under a fixed name outlives the export that made it. */
    public function testPdfsThatCannotBePrintedGoOnlyIntoAReportArchive(): void
    {
        $ast = (new ParserFactory())->createForHostVersion()->parse((new Filesystem())->readFile(self::CUSTOM_REPORT_PATH));
        self::assertNotNull($ast);

        self::assertSame([], self::lines($ast, static fn(Node $node): bool => $node instanceof FuncCall
            && $node->name instanceof Name && $node->name->toString() === 'zip_content'));
        self::assertCount(1, self::lines($ast, static fn(Node $node): bool => $node instanceof New_
            && $node->class instanceof Name && $node->class->toString() === 'ReportArchive'));

        $guards = (new NodeFinder())->find($ast, static fn(Node $node): bool => $node instanceof If_
            && array_filter($node->stmts, static fn(Stmt $stmt): bool => $stmt instanceof Expression
                && $stmt->expr instanceof MethodCall
                && $stmt->expr->var instanceof Variable && $stmt->expr->var->name === 'archive'
                && $stmt->expr->name instanceof Identifier && $stmt->expr->name->toString() === 'add') !== []);
        self::assertSame(
            [
                <<<'PHP'
                $PDF_FAX !== 1 && is_string($pdfTemp) && $pdfTemp !== ''
                PHP,
                '$archive instanceof ReportArchive',
            ],
            array_map(static fn(Node $guard): string => $guard instanceof If_ ? (new Standard())->prettyPrintExpr($guard->cond) : '', $guards),
        );
    }

    /** Matches only a check whose answer is kept: $extension = ReportDocumentExtension::resolve(...). */
    private static function isTypeCheck(Node $node): bool
    {
        return $node instanceof Assign
            && $node->var instanceof Variable && $node->var->name === 'extension'
            && $node->expr instanceof StaticCall
            && $node->expr->class instanceof Name && $node->expr->class->toString() === 'ReportDocumentExtension'
            && $node->expr->name instanceof Identifier && $node->expr->name->toString() === 'resolve';
    }

    private static function isConversion(Node $node): bool
    {
        if (!$node instanceof MethodCall || !$node->name instanceof Identifier || $node->name->toString() !== 'retrieve_action') {
            return false;
        }
        $originalFile = $node->args[3] ?? null;

        return $originalFile instanceof Arg
            && $originalFile->value instanceof ConstFetch
            && $originalFile->value->name->toLowerString() === 'false';
    }

    /**
     * @param array<Node> $ast
     * @param callable(Node): bool $matches
     * @return list<int>
     */
    private static function lines(array $ast, callable $matches): array
    {
        return array_map(static fn(Node $node): int => $node->getStartLine(), array_values((new NodeFinder())->find($ast, $matches)));
    }
}
