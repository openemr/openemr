<?php

/**
 * Routed statement pages and the layout form paragraph service.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\LBF {
    if (!function_exists(__NAMESPACE__ . '\\xl')) {
        function xl(string $constant): string
        {
            return $constant;
        }
    }
    if (!function_exists(__NAMESPACE__ . '\\xlt')) {
        function xlt(string $constant): string
        {
            return $constant;
        }
    }
}

namespace OpenEMR\Tests\Isolated\Services\LBF {
    use OpenEMR\Common\Database\SqlQueryException;
    use OpenEMR\Common\Http\CurrentRequest;
    use OpenEMR\Common\Http\HttpRestRequest;
    use OpenEMR\Services\LBF\Controller\GenerateController;
    use OpenEMR\Services\LBF\ParagraphSave;
    use OpenEMR\Services\LBF\Queries;
    use OpenEMR\Services\LBF\StatementEntry;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use Symfony\Component\HttpFoundation\Request;

    final class StatementRoutingAndParagraphTest extends TestCase
    {
        /** @var array<mixed> */
        private array $originalGet = [];

        protected function setUp(): void
        {
            parent::setUp();
            $this->originalGet = $_GET;
        }

        protected function tearDown(): void
        {
            $_GET = $this->originalGet;
            CurrentRequest::reset();
            parent::tearDown();
        }

        /**
         * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
         * @return iterable<string, array{string, string, string, ?string}>
         */
        public static function routes(): iterable
        {
            foreach (['GET', 'POST'] as $method) {
                yield "generate $method" => [$method, '/app/lbf-statements/generate?pid=3', '', 'generate'];
                yield "rules $method" => [$method, '/openemr/app/lbf-statements/rules', '/openemr', 'admin'];
            }
            yield 'open rewritten' => ['GET', '/openemr/app/index.php/lbf-statements/open?pid=3', '/openemr', 'open'];
            yield 'doubled slash from an older nginx rewrite' => ['GET', '/openemr/app//index.php/lbf-statements/generate', '/openemr', 'generate'];
            yield 'unknown' => ['GET', '/app/lbf-statements/unknown', '', null];
            yield 'other root' => ['GET', '/other/app/lbf-statements/generate', '/openemr', null];
            yield 'legacy' => ['GET', '/interface/forms/LBF/new.php?statement=generate', '', null];
        }

        #[DataProvider('routes')]
        public function testRoutes(string $method, string $uri, string $webRoot, ?string $expected): void
        {
            $request = Request::create($uri, $method);
            self::assertSame($expected, StatementEntry::match($request, $webRoot));
        }

        public function testGeneratedPathsMatchTheirRoutes(): void
        {
            foreach (['generate', 'admin', 'open'] as $page) {
                self::assertSame($page, StatementEntry::match(Request::create(StatementEntry::path($page)), ''));
            }
        }

        public function testRootFallbackRestoresDroppedQueryParameters(): void
        {
            $uri = '/app/lbf-statements/open?pid=3&form_id=LBFecho&csrf_token_form=token&site=other';
            $request = Request::create($uri);
            $request->query->replace([]);
            $request->server->set('QUERY_STRING', '');

            StatementEntry::restoreRootFallbackQuery($request);

            $expected = ['pid' => '3', 'form_id' => 'LBFecho', 'csrf_token_form' => 'token', 'site' => 'other'];
            self::assertSame($expected, $request->query->all());
            // Site selection in globals.php reads $_GET.
            self::assertSame($expected, $_GET);
            self::assertSame('pid=3&form_id=LBFecho&csrf_token_form=token&site=other', $request->server->getString('QUERY_STRING'));

            $existing = Request::create('/app/lbf-statements/generate?pid=4');
            StatementEntry::restoreRootFallbackQuery($existing);
            self::assertSame(['pid' => '4'], $existing->query->all());
        }

        public function testWebRootMatchesTheInstallLocation(): void
        {
            $project = (string) realpath(__DIR__);
            $request = Request::create('/app/lbf-statements/generate');
            $request->server->set('DOCUMENT_ROOT', dirname($project));
            self::assertSame('/' . basename($project), StatementEntry::webRoot($request, $project));

            $request->server->set('DOCUMENT_ROOT', $project);
            self::assertSame('', StatementEntry::webRoot($request, $project));
        }

        public function testRootFallbackRespectsDocumentRootBoundary(): void
        {
            $base = sys_get_temp_dir() . '/lbf-root-' . bin2hex(random_bytes(4));
            $document = $base . '/html';
            $sibling = $base . '/html-openemr';
            $nested = $document . '/openemr';
            try {
                mkdir($nested, 0700, true);
                mkdir($sibling, 0700, true);
                $request = Request::create('/app/lbf-statements/generate');
                $request->server->set('DOCUMENT_ROOT', $document);
                self::assertTrue(StatementEntry::isRootFallback($request, $document));
                self::assertTrue(StatementEntry::isRootFallback($request, $sibling));

                $sub = Request::create('/openemr/app/lbf-statements/generate');
                $sub->server->set('DOCUMENT_ROOT', $document);
                self::assertTrue(StatementEntry::isRootFallback($sub, $nested));
                self::assertFalse(StatementEntry::isRootFallback($sub, $document));
            } finally {
                @rmdir($nested);
                @rmdir($document);
                @rmdir($sibling);
                @rmdir($base);
            }
        }

        public function testRootFallbackAcceptsAnAliasInstallOutsideTheDocumentRoot(): void
        {
            $base = sys_get_temp_dir() . '/lbf-alias-' . bin2hex(random_bytes(4));
            $document = $base . '/html';
            $alias = $base . '/openemr';
            $sibling = $base . '/html-openemr';
            try {
                mkdir($document, 0700, true);
                mkdir($alias, 0700, true);
                mkdir($sibling, 0700, true);
                $fallback = static function (string $uri, string $project) use ($document): bool {
                    $request = Request::create($uri);
                    $request->server->set('DOCUMENT_ROOT', $document);
                    return StatementEntry::isRootFallback($request, $project);
                };
                self::assertTrue($fallback('/openemr/app/lbf-statements/generate', $alias));
                self::assertTrue($fallback('/openemr/app/index.php/lbf-statements/open', $alias));
                self::assertFalse($fallback('/other/app/lbf-statements/generate', $alias));
                self::assertFalse($fallback('/openemr/interface/login/login.php', $alias));
                self::assertTrue($fallback('/html-openemr/app/lbf-statements/generate', $sibling));
                self::assertFalse($fallback('/-openemr/app/lbf-statements/generate', $sibling));
                $webRoot = static function (string $project) use ($document): string {
                    $request = Request::create('/app/lbf-statements/generate');
                    $request->server->set('DOCUMENT_ROOT', $document);
                    return StatementEntry::webRoot($request, $project);
                };
                self::assertSame('', $webRoot($document));
                self::assertSame('/openemr', $webRoot($alias));
                self::assertSame('/html-openemr', $webRoot($sibling));
            } finally {
                @rmdir($sibling);
                @rmdir($alias);
                @rmdir($document);
                @rmdir($base);
            }
        }

        public function testPortalSessionIsDenied(): void
        {
            ob_start();
            try {
                StatementEntry::dispatch(Request::create('/app/lbf-statements/generate'), '', true);
                $body = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            self::assertSame('Access Denied', $body);
        }

        public function testUnknownPathIsNotFound(): void
        {
            ob_start();
            try {
                StatementEntry::dispatch(Request::create('/app/lbf-statements/unknown'), '', false);
                $body = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            self::assertSame('That page was not found.', $body);
        }

        public function testParagraphConflicts(): void
        {
            $stored = 'Generated paragraph';
            $queries = new class ($stored) extends Queries {
                public function __construct(private readonly string $stored)
                {
                }

                public function querySingleRow(string $sql, array $params = []): mixed
                {
                    return ['field_value' => $this->stored];
                }
            };
            $make = static function (string $field, string $baseline, bool $locked) use ($queries): ParagraphSave {
                CurrentRequest::set(HttpRestRequest::create('/interface/forms/LBF/new.php', 'POST', [
                    'form_statement_field' => $field,
                    'form_statement_baseline' => $baseline,
                ]));
                $save = new ParagraphSave($queries);
                $save->begin(true, 0, 'LBFecho');
                foreach (['field' => 'stmt_paragraph', 'locked' => $locked] as $name => $value) {
                    (new \ReflectionProperty(ParagraphSave::class, $name))->setValue($save, $value);
                }
                return $save;
            };
            $current = GenerateController::paragraphBaseline(7, 'stmt_paragraph', $stored);

            $save = $make('stmt_paragraph', $current, true);
            self::assertTrue($save->mayWrite(7, 7, 'stmt_paragraph', 'Edited'));
            self::assertFalse($save->kept);

            $save = $make('stmt_paragraph', 'stale', true);
            self::assertTrue($save->mayWrite(7, 7, 'other_field', 'Edited'));
            self::assertTrue($save->mayWrite(7, 7, 'stmt_paragraph', $stored));
            self::assertFalse($save->mayWrite(7, 7, 'stmt_paragraph', 'Draft'));
            self::assertTrue($save->kept);
            self::assertSame(
                'Other error. The statement paragraph changed after this form was opened, so that field was not saved.',
                $save->appendConflictMessage('Other error.')
            );

            $save = $make('old_paragraph', 'stale', true);
            self::assertFalse($save->mayWrite(7, 7, 'old_paragraph', 'Old draft'));
            self::assertFalse($save->mayWrite(7, 7, 'stmt_paragraph', 'New draft'));
            $rendered = $save->render(7, null);
            self::assertSame(['Old draft', 'New draft'], $rendered['rejected']);
            self::assertNull($rendered['baseline']);
            self::assertNull($rendered['baselineField']);

            $save->lookupFailed = true;
            $rendered = $save->render(7, null);
            self::assertSame('stale', $rendered['baseline']);
            self::assertSame('old_paragraph', $rendered['baselineField']);

            $save = $make('stmt_paragraph', $current, false);
            self::assertFalse($save->mayWrite(7, 7, 'stmt_paragraph', $stored));
        }

        public function testAFailedParagraphReadKeepsTheDraft(): void
        {
            $queries = new class extends Queries {
                public int $reads = 0;

                public function querySingleRow(string $sql, array $params = []): mixed
                {
                    $this->reads++;
                    throw new SqlQueryException($sql, 'read failed');
                }
            };
            CurrentRequest::set(HttpRestRequest::create('/interface/forms/LBF/new.php', 'POST', [
                'form_statement_field' => 'stmt_paragraph',
                'form_statement_baseline' => 'baseline',
            ]));
            $save = new ParagraphSave($queries);
            foreach (['field' => 'stmt_paragraph', 'locked' => true] as $name => $value) {
                (new \ReflectionProperty(ParagraphSave::class, $name))->setValue($save, $value);
            }

            // The stored paragraph could not be read, so it is not overwritten and the draft is kept.
            self::assertFalse($save->mayWrite(7, 7, 'stmt_paragraph', 'Draft'));
            self::assertTrue($save->mayWrite(7, 7, 'other_field', 'Other'));
            self::assertTrue($save->kept);
            self::assertSame(
                'Could not check the statement paragraph, so that field was not saved. Try again.',
                $save->appendConflictMessage('')
            );
            $rendered = $save->render(7, null);
            self::assertSame(['Draft'], $rendered['rejected']);

            // A failed forms lookup leaves the paragraph unlocked, so it is kept as well.
            $unlocked = new ParagraphSave($queries);
            (new \ReflectionProperty(ParagraphSave::class, 'field'))->setValue($unlocked, 'stmt_paragraph');
            $unlocked->lock(7, 7, 'LBFecho');
            self::assertFalse($unlocked->mayWrite(7, 7, 'stmt_paragraph', 'Draft'));
            self::assertSame(
                'Could not check the statement paragraph, so that field was not saved. Try again.',
                $unlocked->appendConflictMessage(null)
            );
        }

        public function testAFailedParagraphReadOnRenderGivesNoBaseline(): void
        {
            $queries = new class extends Queries {
                public int $paragraphReads = 0;

                public function querySingleRow(string $sql, array $params = []): mixed
                {
                    if (str_contains($sql, 'lbf_data')) {
                        $this->paragraphReads++;
                        throw new SqlQueryException($sql, 'read failed');
                    }
                    return str_contains($sql, 'lbf_statement_forms')
                        ? ['paragraph_field_id' => 'stmt_paragraph']
                        : ['grp_form_id' => 'LBFecho'];
                }

                public function fetchRecords(string $sql, array $binds = []): array
                {
                    return [['field_id' => 'stmt_paragraph', 'data_type' => 3, 'source' => 'F', 'edit_options' => '']];
                }
            };
            CurrentRequest::set(HttpRestRequest::create('/interface/forms/LBF/new.php', 'GET'));
            $rendered = (new ParagraphSave($queries))->render(7, 'LBFecho');
            self::assertSame(1, $queries->paragraphReads);
            self::assertFalse($rendered['loaded']);
            self::assertSame('', $rendered['field']);
            self::assertNull($rendered['baseline']);
            self::assertNull($rendered['baselineField']);
        }

        public function testFailedLayoutLockStopsTheSave(): void
        {
            $queries = new class extends Queries {
                /** @var list<string> */
                public array $calls = [];

                public function acquireLock(string $name, int $timeoutSeconds = 10): bool
                {
                    $this->calls[] = 'acquire';
                    return false;
                }

                public function releaseLock(string $name): void
                {
                    $this->calls[] = 'release';
                }
            };
            CurrentRequest::set(HttpRestRequest::create('/interface/forms/LBF/new.php', 'POST'));
            $save = new ParagraphSave($queries);
            $save->begin(true, 7, 'LBFecho');
            self::assertTrue($save->lookupFailed);
            self::assertSame('Could not check the statement paragraph, so this form was not saved. Try again.', $save->error);
            $save->release();
            self::assertSame(['acquire'], $queries->calls);
        }
    }
}
