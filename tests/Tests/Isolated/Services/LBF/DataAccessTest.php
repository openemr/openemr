<?php

/**
 * Layout, LBF I/O, and rule repository tests against a Queries fake.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\LBF {

    use OpenEMR\Services\LBF\BandLockException;
    use OpenEMR\Services\LBF\BandOverlapException;
    use OpenEMR\Services\LBF\InvertedBoundsException;
    use OpenEMR\Services\LBF\LayoutCatalog;
    use OpenEMR\Services\LBF\LbfReader;
    use OpenEMR\Services\LBF\LbfWriter;
    use OpenEMR\Services\LBF\Queries;
    use OpenEMR\Services\LBF\RuleNotFoundException;
    use OpenEMR\Services\LBF\StatementRepository;
    use PHPUnit\Framework\TestCase;

    final class FakeQueries extends Queries
    {
        /** @var list<mixed> */
        public array $queue = [];
        /** @var list<array{op:string,sql:string,binds:mixed}> */
        public array $calls = [];
        public int $insertId = 42;
        public int $transactions = 0;
        public bool $lockSucceeds = true;
        public ?\Throwable $fetchFailure = null;
        public ?\Throwable $formsFailure = null;
        public bool $unlockThrows = false;
        /** @var list<array{op:string,name:string}> */
        public array $locks = [];

        /**
         * @param array<int|string, mixed> $binds
         * @return list<array<mixed>>
         */
        public function fetchRecords(string $sql, array $binds = []): array
        {
            $this->calls[] = ['op' => 'fetch', 'sql' => $sql, 'binds' => $binds];
            if ($this->fetchFailure !== null && str_contains($sql, 'module_lbf_statement_rules')) {
                throw $this->fetchFailure;
            }
            if (str_contains($sql, 'FROM layout_options') && str_contains($sql, 'uor > 0')) {
                if (array_key_exists(0, $this->queue)) {
                    $peek = $this->queue[0];
                    if (is_array($peek) && isset($peek[0]) && is_array($peek[0]) && array_key_exists('field_id', $peek[0])) {
                        return $this->rowsFromQueueItem(array_shift($this->queue));
                    }
                }
                return [
                    ['field_id' => 'n', 'data_type' => 2, 'title' => 'N', 'list_id' => '', 'seq' => 1, 'group_id' => '1'],
                    ['field_id' => 'num', 'data_type' => 2, 'title' => 'Num', 'list_id' => '', 'seq' => 2, 'group_id' => '1'],
                ];
            }
            return $this->rowsFromQueueItem(array_shift($this->queue));
        }

        /**
         * @return list<array<mixed>>
         */
        private function rowsFromQueueItem(mixed $next): array
        {
            if (!is_array($next)) {
                return [];
            }
            $out = [];
            foreach ($next as $row) {
                if (is_array($row)) {
                    $out[] = $row;
                }
            }
            return $out;
        }

        /**
         * @param array<int|string, mixed> $params
         */
        public function querySingleRow(string $sql, array $params = []): mixed
        {
            $this->calls[] = ['op' => 'one', 'sql' => $sql, 'binds' => $params];
            if ($this->formsFailure !== null && str_contains($sql, 'module_lbf_statement_forms')) {
                $failure = $this->formsFailure;
                $this->formsFailure = null;
                throw $failure;
            }
            if (
                str_contains($sql, 'layout_group_properties')
                && str_contains($sql, 'grp_activity = 1')
                && str_contains($sql, "grp_group_id = ''")
            ) {
                if (array_key_exists(0, $this->queue)) {
                    $peek = $this->queue[0];
                    if ($peek === null || (is_array($peek) && array_key_exists('grp_form_id', $peek))) {
                        return array_shift($this->queue);
                    }
                }
                $form = $params[0] ?? '';
                return is_string($form) ? ['grp_form_id' => $form] : null;
            }
            if ($this->queue === []) {
                return null;
            }
            return array_shift($this->queue);
        }

        /**
         * @param array<int|string, mixed> $binds
         */
        public function sqlStatementThrowException(string $sql, array $binds = []): mixed
        {
            $this->calls[] = ['op' => 'exec', 'sql' => $sql, 'binds' => $binds];
            return true;
        }

        /**
         * @param array<int|string, mixed> $binds
         */
        public function sqlInsert(string $sql, array $binds = []): int
        {
            $this->calls[] = ['op' => 'insert', 'sql' => $sql, 'binds' => $binds];
            return $this->insertId;
        }

        /**
         * @template T
         * @param callable(): T $action
         * @return T
         */
        public function inTransaction(callable $action): mixed
        {
            $this->transactions++;
            $this->calls[] = ['op' => 'tx', 'sql' => 'inTransaction', 'binds' => []];
            return $action();
        }

        /**
         * Record GET_LOCK in the fake and return the configured result.
         */
        public function acquireLock(string $name, int $timeoutSeconds = 10): bool
        {
            $this->calls[] = ['op' => 'lock', 'sql' => 'GET_LOCK', 'binds' => [$name, $timeoutSeconds]];
            $this->locks[] = ['op' => 'get', 'name' => $name];
            return $this->lockSucceeds;
        }

        /**
         * Record RELEASE_LOCK in the fake.
         */
        public function releaseLock(string $name): void
        {
            $this->calls[] = ['op' => 'unlock', 'sql' => 'RELEASE_LOCK', 'binds' => [$name]];
            $this->locks[] = ['op' => 'release', 'name' => $name];
            if ($this->unlockThrows) {
                throw new \OpenEMR\Common\Database\SqlQueryException(
                    'SELECT RELEASE_LOCK(CONCAT(?, MD5(DATABASE())))',
                    'RELEASE_LOCK failed',
                );
            }
        }
    }

    final class DataAccessTest extends TestCase
    {
        private FakeQueries $sql;

        /**
         * Create fixtures for this test case.
         */
        protected function setUp(): void
        {
            $this->sql = new FakeQueries();
        }

        /**
         * List LBF layouts and skip empty field ids.
         */
        public function testListAndFieldMeta(): void
        {
            $this->sql->queue[] = [
                ['grp_form_id' => 'LBFecho', 'grp_title' => 'Echo'],
                [0 => 'skip-me'],
            ];
            $catalog = new LayoutCatalog($this->sql);
            $this->assertSame(
                [['form_id' => 'LBFecho', 'title' => 'Echo']],
                $catalog->listLbfForms()
            );

            $this->sql->queue[] = [
                ['field_id' => 'findings', 'data_type' => 3, 'title' => 'Findings', 'list_id' => '', 'seq' => 1, 'group_id' => '1'],
                ['field_id' => '', 'data_type' => 3, 'title' => 'No', 'list_id' => '', 'seq' => 2, 'group_id' => '1'],
            ];
            $meta = $catalog->fieldMeta('LBFecho');
            $this->assertSame(3, $meta['findings']['data_type']);
            $this->assertArrayNotHasKey('', $meta);
        }

        /**
         * Prefer the configured field, then summary_comments.
         */
        public function testParagraphFieldPrefersSummaryThenTextarea(): void
        {
            $catalog = new LayoutCatalog($this->sql);
            $this->sql->queue[] = ['paragraph_field_id' => 'custom_box'];
            $this->sql->queue[] = [
                ['field_id' => 'custom_box', 'data_type' => 3, 'title' => 'Box', 'list_id' => '', 'seq' => 1, 'group_id' => '1'],
            ];
            $this->assertSame('custom_box', $catalog->paragraphField('LBFecho'));

            $this->sql->queue[] = null;
            $this->sql->queue[] = [
                ['field_id' => 'summary_comments', 'data_type' => 3, 'title' => 'Sum', 'list_id' => '', 'seq' => 1, 'group_id' => '1'],
            ];
            $this->assertSame('summary_comments', $catalog->paragraphField('LBFecho'));
        }

        /**
         * Another textarea is not a statement target.
         */
        public function testParagraphFieldRejectsAHistoryTextarea(): void
        {
            $catalog = new LayoutCatalog($this->sql);
            $this->sql->queue[] = ['paragraph_field_id' => 'notes'];
            $this->sql->queue[] = [
                ['field_id' => 'notes', 'data_type' => 3, 'title' => 'Notes', 'list_id' => '', 'seq' => 1, 'group_id' => '1', 'edit_options' => 'H'],
                ['field_id' => 'summary_comments', 'data_type' => 3, 'title' => 'Sum', 'list_id' => '', 'seq' => 2, 'group_id' => '1'],
            ];
            $this->assertSame('', $catalog->paragraphField('LBFecho'));
        }

        public function testParagraphFieldRejectsAReadOnlyTextarea(): void
        {
            $catalog = new LayoutCatalog($this->sql);
            $this->sql->queue[] = ['paragraph_field_id' => 'notes'];
            $this->sql->queue[] = [
                ['field_id' => 'notes', 'data_type' => 3, 'title' => 'Notes', 'list_id' => '', 'seq' => 1, 'group_id' => '1', 'edit_options' => '0'],
                ['field_id' => 'summary_comments', 'data_type' => 3, 'title' => 'Sum', 'list_id' => '', 'seq' => 2, 'group_id' => '1'],
            ];
            $this->assertSame('', $catalog->paragraphField('LBFecho'));
        }

        public function testParagraphFieldDoesNotUseAnotherTextarea(): void
        {
            $catalog = new LayoutCatalog($this->sql);
            $this->sql->queue[] = null;
            $this->sql->queue[] = [
                ['field_id' => 'notes', 'data_type' => 3, 'title' => 'Notes', 'list_id' => '', 'seq' => 1, 'group_id' => '1'],
            ];
            $this->assertSame('', $catalog->paragraphField('LBFecho'));
        }

        /**
         * A stored paragraph field that is no longer a textarea is not used.
         */
        public function testParagraphFieldIgnoresInvalidConfiguredTarget(): void
        {
            $catalog = new LayoutCatalog($this->sql);
            $this->sql->queue[] = ['paragraph_field_id' => 'num'];
            $this->sql->queue[] = [
                ['field_id' => 'num', 'data_type' => 2, 'title' => 'N', 'list_id' => '', 'seq' => 1, 'group_id' => '1'],
                ['field_id' => 'summary_comments', 'data_type' => 3, 'title' => 'Sum', 'list_id' => '', 'seq' => 1, 'group_id' => '1'],
            ];
            $this->assertSame('', $catalog->paragraphField('LBFecho'));

            $this->sql->queue[] = ['paragraph_field_id' => 'gone'];
            $this->sql->queue[] = [
                ['field_id' => 'notes', 'data_type' => 3, 'title' => 'N', 'list_id' => '', 'seq' => 1, 'group_id' => '1'],
            ];
            $this->assertSame('', $catalog->paragraphField('LBFecho'));
        }

        /**
         * Reject a non-textarea destination field.
         */
        public function testSaveParagraphFieldRejectsNonTextarea(): void
        {
            $catalog = new LayoutCatalog($this->sql);
            $this->sql->queue[] = [
                ['field_id' => 'num', 'data_type' => 2, 'title' => 'N', 'list_id' => '', 'seq' => 1, 'group_id' => '1'],
            ];
            $this->expectException(\InvalidArgumentException::class);
            $catalog->saveParagraphField('LBFecho', 'num');
        }

        public function testSaveParagraphFieldRejectsAReadOnlyTextarea(): void
        {
            $catalog = new LayoutCatalog($this->sql);
            $this->sql->queue[] = [
                ['field_id' => 'notes', 'data_type' => 3, 'title' => 'Notes', 'list_id' => '', 'seq' => 1, 'group_id' => '1', 'edit_options' => '0'],
            ];
            $this->expectException(\InvalidArgumentException::class);
            $catalog->saveParagraphField('LBFecho', 'notes');
        }

        /**
         * Persist a textarea as the paragraph field.
         */
        public function testSaveParagraphFieldWritesTextarea(): void
        {
            $catalog = new LayoutCatalog($this->sql);
            $this->sql->queue[] = [
                ['field_id' => 'notes', 'data_type' => 3, 'title' => 'N', 'list_id' => '', 'seq' => 1, 'group_id' => '1'],
            ];
            $catalog->saveParagraphField('LBFecho', 'notes');
            $execs = array_values(array_filter(
                $this->sql->calls,
                static fn (array $call): bool => $call['op'] === 'exec'
            ));
            $this->assertCount(1, $execs);
            $this->assertStringContainsString('module_lbf_statement_forms', $execs[0]['sql']);
        }

        /**
         * Insert stmt_paragraph when the layout has none.
         */
        public function testEnsureParagraphFieldInsertsWhenMissing(): void
        {
            $catalog = new LayoutCatalog($this->sql);
            // A leading null is the inactive-layout answer. No paragraph
            // destination is configured. The missing paragraph is an empty
            // field id, then the group the insert uses.
            $this->sql->queue[] = ['paragraph_field_id' => ''];
            $this->sql->queue[] = ['field_id' => ''];
            $this->sql->queue[] = ['grp_group_id' => '2'];
            $this->sql->queue[] = [
                ['field_id' => 'stmt_paragraph', 'data_type' => 3, 'title' => 'Generated statements', 'list_id' => '', 'seq' => 1, 'group_id' => '2'],
            ];
            $this->assertSame('stmt_paragraph', $catalog->ensureParagraphField('LBFecho'));
            $inserts = array_values(array_filter(
                $this->sql->calls,
                static fn (array $call): bool => $call['op'] === 'exec' && str_contains($call['sql'], 'INSERT INTO layout_options')
            ));
            $this->assertSame(['LBFecho', '2'], $inserts[0]['binds'] ?? null);
        }

        /**
         * Load a patient name and check encounter ownership.
         */
        public function testReaderPatientAndOwnership(): void
        {
            $reader = new LbfReader($this->sql);
            $this->assertNull($reader->patientName(0));
            $this->sql->queue[] = ['pid' => 1, 'fname' => 'Ted', 'lname' => 'Shaw'];
            $this->assertSame(['pid' => 1, 'name' => 'Shaw, Ted'], $reader->patientName(1));
            $this->sql->queue[] = ['encounter' => 9];
            $this->assertTrue($reader->encounterOwnedBy(1, 9));
            $this->assertFalse($reader->encounterOwnedBy(1, 9));
        }

        /**
         * Load encounter instances and lbf_data values.
         */
        public function testReaderInstancesAndValues(): void
        {
            $reader = new LbfReader($this->sql);
            $this->assertSame([], $reader->instancesOnEncounter(0, 1, ['LBFecho']));
            $this->assertSame([], $reader->formdirsForPatient(1, []));
            $this->sql->queue[] = [
                ['formdir' => 'LBFecho', 'form_id' => 12, 'form_name' => 'Echo'],
                [0 => 'x'],
            ];
            $onEnc = $reader->instancesOnEncounter(1, 5, ['LBFecho']);
            $this->assertSame(12, $onEnc[0]['instance_id']);

            $this->sql->queue[] = [
                ['formdir' => 'LBFecho'],
                ['formdir' => 'LBFecho'],
                ['formdir' => ''],
            ];
            $this->assertSame(['LBFecho'], $reader->formdirsForPatient(1, ['LBFecho']));

            $this->sql->queue[] = [
                ['form_id' => 3, 'encounter' => 8, 'date' => '2026-01-02', 'form_name' => 'Echo', 'encounter_date' => '', 'reason' => str_repeat('r', 90)],
            ];
            $list = $reader->instancesForPatient('LBFecho', 1);
            $this->assertSame(3, $list[0]['instance_id']);
            $this->assertSame(8, $list[0]['encounter']);
            $this->assertStringEndsWith('...', $list[0]['reason']);

            $this->sql->queue[] = ['id' => 1, 'pid' => 1, 'encounter' => 8, 'formdir' => 'LBFecho', 'form_id' => 3, 'date' => '2026-01-02'];
            $row = $reader->instanceRow(3, 'LBFecho');
            $this->assertNotNull($row);
            $this->assertSame(1, $row['pid']);

            $this->sql->queue[] = [
                ['field_id' => 'findings', 'field_value' => 'mild'],
                ['field_id' => '', 'field_value' => 'x'],
            ];
            $this->assertSame(['findings' => 'mild'], $reader->readValues(3));
        }

        /**
         * Insert, replace, and delete lbf_data rows.
         */
        public function testWriterInsertUpdateDelete(): void
        {
            $writer = new LbfWriter($this->sql);
            $writer->write(3, ['notes' => 'hi', 'gone' => ''], ['gone' => 'old'], [
                ['field_id' => ''],
                ['field_id' => 'notes'],
                ['field_id' => 'gone'],
            ]);
            $ops = array_column($this->sql->calls, 'op');
            $this->assertContains('exec', $ops);
            $writer->write(3, ['notes' => 'hi'], [], [['field_id' => 'notes']]);
            $last = $this->sql->calls[array_key_last($this->sql->calls)] ?? null;
            $this->assertIsArray($last);
            $this->assertSame('exec', $last['op']);
        }

        /**
         * List, load, insert, and update statement rules.
         */
        public function testRepositoryRulesAndSave(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = [['form_id' => 'LBFecho'], [0 => 'x']];
            $this->assertSame(['LBFecho'], $repo->formIdsWithRules());

            $missing = new StatementRepository($this->sql);
            $this->sql->fetchFailure = new \OpenEMR\Common\Database\SqlQueryException(
                'SELECT DISTINCT form_id FROM module_lbf_statement_rules',
                'the table is missing'
            );
            $this->assertSame([], $missing->formIdsWithRules());
            $this->sql->fetchFailure = null;

            $this->sql->queue[] = [['id' => 1, 'form_id' => 'LBFecho', 'source_field_id' => 'n', 'op' => 'band', 'enabled' => 1]];
            $this->assertCount(1, $repo->rulesForForm('LBFecho', true));

            $this->sql->queue[] = ['id' => 2, 'form_id' => 'LBFecho', 'op' => 'band'];
            $rule = $repo->getRule(2);
            $this->assertNotNull($rule);
            $this->assertSame(2, $rule['id']);

            $this->sql->queue[] = [];
            $id = $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 1,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'statement_text' => 'In range.',
                'seq' => 10,
                'enabled' => 1,
            ]);
            $this->assertSame(42, $id);

            $this->sql->queue[] = [
                'id' => 7,
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'parse_severity',
                'enabled' => 1,
            ];
            $this->sql->queue[] = ['id' => 7];
            $this->assertSame(7, $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'parse_severity',
                'match_token' => 'mild',
                'statement_text' => 'Mild.',
                'enabled' => 1,
            ], 7));

            $this->sql->queue[] = ['id' => 7, 'form_id' => 'LBFecho', 'source_field_id' => 'n', 'op' => 'parse_severity', 'enabled' => 0];
            $this->sql->queue[] = ['id' => 7, 'form_id' => 'LBFecho', 'source_field_id' => 'n', 'op' => 'parse_severity', 'enabled' => 0];
            $this->sql->queue[] = ['id' => 7];
            $repo->setEnabled(7, true);

            $repo->logRun('LBFecho', 1, 3, 'admin', 'overwrite');
            $last = $this->sql->calls[array_key_last($this->sql->calls)] ?? null;
            $this->assertIsArray($last);
            $this->assertSame('insert', $last['op']);
        }

        /**
         * Reject an enabled band that overlaps another.
         */
        public function testRepositoryRejectsOverlap(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = [[
                'id' => 1,
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'source_field_id_2' => '',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 5,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'enabled' => 1,
            ]];
            $this->expectException(BandOverlapException::class);
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => 4,
                'max_value' => 9,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'enabled' => 1,
                'statement_text' => 'X',
            ]);
        }

        /**
         * Reject a band whose minimum is above its maximum.
         */
        public function testRepositoryRejectsABoundThatDoesNotFitTheColumn(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->expectException(\InvalidArgumentException::class);
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => 1,
                'max_value' => 100000000,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'enabled' => 1,
                'statement_text' => 'X',
            ]);
        }

        public function testRepositoryRejectsANegativeBoundThatDoesNotFitTheColumn(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->expectException(\InvalidArgumentException::class);
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => -100000000,
                'max_value' => -1,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'enabled' => 1,
                'statement_text' => 'X',
            ]);
        }

        public function testRepositoryRejectsBoundsThatRoundIntoAPoint(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->expectException(InvertedBoundsException::class);
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => 1.00004,
                'max_value' => 1,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'enabled' => 1,
                'statement_text' => 'X',
            ]);
        }

        public function testRepositoryRejectsInvertedBounds(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->expectException(InvertedBoundsException::class);
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => 9,
                'max_value' => 1,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'enabled' => 1,
                'statement_text' => 'X',
            ]);
        }

        /**
         * Wrap lbf_data writes in one transaction.
         */
        public function testWriterRunsInsideTransaction(): void
        {
            $writer = new LbfWriter($this->sql);
            $writer->write(3, ['notes' => 'hi', 'gone' => ''], ['gone' => 'old'], [
                ['field_id' => 'notes'],
                ['field_id' => 'gone'],
            ]);
            $this->assertSame(1, $this->sql->transactions);
            $ops = array_column($this->sql->calls, 'op');
            $this->assertSame('tx', $ops[0] ?? null);
            $this->assertContains('exec', $ops);
        }

        /**
         * Hold GET_LOCK across save and enable, and release after overlap.
         */
        public function testSaveAndEnableShareBandLockAndReleaseOnOverlap(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = [];
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 1,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'statement_text' => 'In range.',
                'enabled' => 1,
            ]);
            $expected = StatementRepository::bandLockName('LBFecho', 'n');
            $layout = LayoutCatalog::layoutLockName('LBFecho');
            /** @var list<array{op: string, name: string}> $held */
            $held = [
                ['op' => 'get', 'name' => $layout],
                ['op' => 'get', 'name' => $expected],
                ['op' => 'release', 'name' => $expected],
                ['op' => 'release', 'name' => $layout],
            ];
            $this->assertLessThanOrEqual(32, strlen($expected));
            $this->assertLessThanOrEqual(32, strlen($layout));
            $this->assertSame(1, $this->sql->transactions);
            $this->assertSame($held, $this->sql->locks);

            $this->sql->locks = [];
            $preview = [
                'id' => 9,
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'source_field_id_2' => '',
                'op' => 'band',
                'min_value' => 2,
                'max_value' => 3,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'enabled' => 0,
            ];
            $this->sql->queue[] = $preview;
            $this->sql->queue[] = $preview;
            $this->sql->queue[] = [];
            $this->sql->queue[] = ['id' => 9];
            $repo->setEnabled(9, true);
            $this->assertSame($held, $this->sql->locks);

            $this->sql->locks = [];
            $this->sql->queue[] = [[
                'id' => 1,
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'source_field_id_2' => '',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 5,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'enabled' => 1,
            ]];
            try {
                $repo->saveRule([
                    'form_id' => 'LBFecho',
                    'source_field_id' => 'n',
                    'op' => 'band',
                    'min_value' => 4,
                    'max_value' => 9,
                    'min_inclusive' => 1,
                    'max_inclusive' => 1,
                    'enabled' => 1,
                    'statement_text' => 'X',
                ]);
                $this->fail('expected overlap');
            } catch (BandOverlapException) {
                $this->assertSame($held, $this->sql->locks);
            }
        }

        /**
         * Look up the destination field without writing layout_options.
         */
        public function testParagraphFieldDoesNotCreateLayoutField(): void
        {
            $catalog = new LayoutCatalog($this->sql);
            $this->sql->queue[] = null;
            $this->sql->queue[] = [
                ['field_id' => 'num', 'data_type' => 2, 'title' => 'N', 'list_id' => '', 'seq' => 1, 'group_id' => '1'],
            ];
            $this->assertSame('', $catalog->paragraphField('LBFecho'));
            $ops = array_column($this->sql->calls, 'op');
            $this->assertNotContains('exec', $ops);
            $this->assertNotContains('insert', $ops);
        }

        /**
         * A parse rule ignores bounds left over from another operator.
         */
        public function testParseSeverityIgnoresLeftoverBounds(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = [
                'id' => 7,
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'parse_severity',
                'enabled' => 1,
            ];
            $this->sql->queue[] = ['id' => 7];
            $this->assertSame(7, $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'parse_severity',
                'source_field_id_2' => 'other',
                'min_value' => 'not-a-number',
                'max_value' => '9',
                'match_token' => 'mild',
                'statement_text' => 'Mild.',
                'enabled' => 1,
            ], 7));
            $update = null;
            foreach ($this->sql->calls as $call) {
                if ($call['op'] === 'exec' && str_contains($call['sql'], 'UPDATE module_lbf_statement_rules')) {
                    $update = $call;
                }
            }
            $this->assertIsArray($update);
            $binds = $update['binds'];
            $this->assertIsArray($binds);
            $this->assertNull($binds[2]);
            $this->assertNull($binds[4]);
            $this->assertNull($binds[5]);
        }

        /**
         * Fail saveRule when the locked rule row is gone.
         */
        public function testSaveRuleRejectsMissingRow(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = [];
            $this->expectException(RuleNotFoundException::class);
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'parse_severity',
                'match_token' => 'mild',
                'statement_text' => 'Mild.',
                'enabled' => 1,
            ], 7);
        }

        /**
         * Fail setEnabled when the locked rule row is gone.
         */
        public function testSetEnabledRejectsMissingRow(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = [];
            $this->expectException(RuleNotFoundException::class);
            $repo->setEnabled(7, true);
        }

        /**
         * Fail save when GET_LOCK is not acquired.
         */
        public function testSaveRuleFailsWhenBandLockIsBusy(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->lockSucceeds = false;
            $this->expectException(BandLockException::class);
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 1,
                'enabled' => 1,
                'statement_text' => 'X',
            ]);
        }

        /**
         * Fail an update when the row disappears after the write.
         */
        public function testSaveRuleRejectsUpdateWhenRowIsGone(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = [
                'id' => 7,
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'parse_severity',
                'enabled' => 1,
            ];
            $this->sql->queue[] = [];
            $this->expectException(RuleNotFoundException::class);
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'parse_severity',
                'match_token' => 'mild',
                'statement_text' => 'Mild.',
                'enabled' => 1,
            ], 7);
        }

        /**
         * Overlap reads lock the pair rows for the rest of the transaction.
         */
        public function testOverlapCheckLocksEnabledBands(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = [];
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 1,
                'enabled' => 1,
                'statement_text' => 'X',
            ]);
            $sql = '';
            foreach ($this->sql->calls as $call) {
                if ($call['op'] === 'fetch' && str_contains($call['sql'], 'FOR UPDATE')) {
                    $sql = $call['sql'];
                    break;
                }
            }
            $this->assertNotSame('', $sql);
            $this->assertStringContainsString("op = 'band'", $sql);
        }

        /**
         * Saving a rule on a non-LBF or inactive form is rejected.
         */
        public function testSaveRuleRejectsInactiveForm(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = null;
            $this->expectException(\InvalidArgumentException::class);
            $repo->saveRule([
                'form_id' => 'LBFold',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 1,
                'enabled' => 1,
                'statement_text' => 'X',
            ]);
        }

        /**
         * A source field that is not on the selected layout cannot be saved.
         */
        public function testSaveRuleRejectsSourceFieldMissingFromLayout(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = [
                ['field_id' => 'n', 'data_type' => 2, 'title' => 'N', 'list_id' => '', 'seq' => 1, 'group_id' => '1'],
            ];
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('Source field is not on this layout.');
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'gone',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 1,
                'enabled' => 1,
                'statement_text' => 'X',
            ]);
        }

        /**
         * A ratio rule without a denominator is not stored.
         */
        public function testSaveRuleRejectsRatioWithoutSecondField(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('A ratio rule needs a second field.');
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'ratio_lt',
                'enabled' => 1,
                'statement_text' => 'X',
            ]);
        }

        /**
         * A typed bound that is not a number is not stored as open-ended.
         */
        public function testSaveRuleRejectsABoundThatIsNotANumber(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('A bound must be a number.');
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => '5 %',
                'max_value' => '',
                'enabled' => 1,
                'statement_text' => 'X',
            ]);
        }

        /**
         * A second source field must also exist on the selected layout.
         */
        public function testSaveRuleRejectsSecondSourceFieldMissingFromLayout(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = [
                ['field_id' => 'n', 'data_type' => 2, 'title' => 'N', 'list_id' => '', 'seq' => 1, 'group_id' => '1'],
            ];
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('Second source field is not on this layout.');
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'source_field_id_2' => 'gone',
                'op' => 'ratio_lt',
                'min_value' => 0.5,
                'enabled' => 1,
                'statement_text' => 'X',
            ]);
        }

        /**
         * A failed RELEASE_LOCK after commit does not turn a saved rule into an error.
         */
        public function testSaveRuleKeepsResultWhenUnlockFails(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->unlockThrows = true;
            $this->sql->queue[] = [];
            $id = $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 1,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'statement_text' => 'In range.',
                'seq' => 10,
                'enabled' => 1,
            ]);
            $this->assertSame(42, $id);
            $lockName = StatementRepository::bandLockName('LBFecho', 'n');
            $layoutName = LayoutCatalog::layoutLockName('LBFecho');
            $this->assertSame(
                [
                    ['op' => 'get', 'name' => $layoutName],
                    ['op' => 'get', 'name' => $lockName],
                    ['op' => 'release', 'name' => $lockName],
                    ['op' => 'release', 'name' => $layoutName],
                ],
                $this->sql->locks
            );
        }

        /**
         * The layout access rule is the top group's grp_aco_spec.
         */
        public function testAcoSpecReadsTheLayoutGroup(): void
        {
            $this->sql->queue[] = ['grp_aco_spec' => 'patients|demo'];
            $catalog = new LayoutCatalog($this->sql);
            $this->assertSame('patients|demo', $catalog->acoSpec('LBFecho'));
        }

        /**
         * A value that is not a layout id is not looked up.
         */
        public function testAcoSpecIsEmptyForABadFormId(): void
        {
            $catalog = new LayoutCatalog($this->sql);
            $this->assertSame('', $catalog->acoSpec('not a form'));
            $this->assertSame([], $this->sql->calls);
        }

        /**
         * A layout with no access rule returns an empty string.
         */
        public function testAcoSpecIsEmptyWhenTheGroupHasNone(): void
        {
            $this->sql->queue[] = ['grp_aco_spec' => ''];
            $catalog = new LayoutCatalog($this->sql);
            $this->assertSame('', $catalog->acoSpec('LBFecho'));
        }

        /**
         * Male and female bands on the same numbers are not the same patient.
         */
        public function testMaleAndFemaleBandsMayUseTheSameNumbers(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = [[
                'id' => 1,
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 10,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'match_token' => 'Female',
                'enabled' => 1,
            ]];
            $id = $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 10,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'match_token' => 'Male',
                'enabled' => 1,
                'statement_text' => 'Male range.',
            ]);
            $this->assertSame(42, $id);
        }

        /**
         * A fallback field does not make an overlapping band legal.
         */
        public function testFallbackFieldDoesNotSplitAnOverlappingBand(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = [[
                'id' => 1,
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'source_field_id_2' => '',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 10,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'match_token' => '',
                'enabled' => 1,
            ]];
            $this->expectException(BandOverlapException::class);
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'source_field_id_2' => 'num',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 10,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'enabled' => 1,
                'statement_text' => 'Same numbers.',
            ]);
        }

        /**
         * A band whose fallback is another band's primary still overlaps.
         */
        public function testAFallbackOntoAnotherPrimaryStillOverlaps(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = [[
                'id' => 1,
                'form_id' => 'LBFecho',
                'source_field_id' => 'num',
                'source_field_id_2' => 'n',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 10,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'match_token' => '',
                'enabled' => 1,
            ]];
            $this->expectException(BandOverlapException::class);
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 10,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'enabled' => 1,
                'statement_text' => 'Same numbers.',
            ]);
        }

        /**
         * A bound that rounds onto an existing edge is an overlap.
         */
        public function testStoredPrecisionRejectsABoundThatRoundsOntoAnEdge(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = [[
                'id' => 1,
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => 0,
                'max_value' => 1,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'match_token' => '',
                'enabled' => 1,
            ]];
            $this->expectException(BandOverlapException::class);
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'band',
                'min_value' => 1.00004,
                'max_value' => 2,
                'min_inclusive' => 1,
                'max_inclusive' => 1,
                'enabled' => 1,
                'statement_text' => 'Rounded.',
            ]);
        }

        /**
         * An update must not move an existing rule to a different layout.
         */
        public function testSaveRuleRejectsMovingRuleToAnotherLayout(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->sql->queue[] = [
                'id' => 7,
                'form_id' => 'LBFother',
                'source_field_id' => 'n',
                'op' => 'parse_severity',
                'enabled' => 1,
            ];
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('Rule does not belong to this layout.');
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'parse_severity',
                'match_token' => 'mild',
                'statement_text' => 'Mild.',
                'enabled' => 1,
            ], 7);
        }

        /**
         * A token list wider than varchar(255) is rejected instead of truncated.
         */
        public function testSaveRuleRejectsOversizedMatchToken(): void
        {
            $repo = new StatementRepository($this->sql);
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('Match token must be 255 characters or fewer.');
            $repo->saveRule([
                'form_id' => 'LBFecho',
                'source_field_id' => 'n',
                'op' => 'parse_severity',
                'match_token' => str_repeat('a', 256),
                'statement_text' => 'Mild.',
                'enabled' => 1,
            ]);
        }


        /**
         * A layout with no rules does not treat summary_comments as a statement field.
         */
        public function testARulelessLayoutDoesNotProtectSummaryComments(): void
        {
            $catalog = new LayoutCatalog($this->sql);
            $this->sql->queue[] = null;
            $this->sql->queue[] = null;
            $this->assertSame('', $catalog->protectedParagraphField('LBFecho'));

            $this->sql->queue[] = null;
            $this->sql->queue[] = ['id' => 9];
            $this->sql->queue[] = [
                [
                    'field_id' => 'summary_comments',
                    'data_type' => 3,
                    'title' => 'Sum',
                    'list_id' => '',
                    'seq' => 1,
                    'group_id' => '1',
                    'source' => 'F',
                    'edit_options' => '',
                    'max_length' => 0,
                ],
            ];
            $this->assertSame('summary_comments', $catalog->protectedParagraphField('LBFecho'));
        }

        /**
         * A missing destination table does not block a layout that has no rules.
         */
        public function testAMissingStatementTableDoesNotProtectARulelessLayout(): void
        {
            $catalog = new LayoutCatalog($this->sql);
            $this->sql->formsFailure = new \OpenEMR\Common\Database\SqlQueryException(
                "SELECT paragraph_field_id FROM module_lbf_statement_forms WHERE form_id = ?",
                "Table 'openemr.module_lbf_statement_forms' doesn't exist",
                sqlError: "Table 'openemr.module_lbf_statement_forms' doesn't exist",
            );
            $this->sql->queue[] = null;
            $this->assertSame('', $catalog->protectedParagraphField('LBFecho'));
        }

        /**
         * A destination read that fails still stops a save when rules exist.
         */
        public function testAFailedDestinationReadStillFailsWhenRulesExist(): void
        {
            $catalog = new LayoutCatalog($this->sql);
            $this->sql->formsFailure = new \OpenEMR\Common\Database\SqlQueryException(
                "SELECT paragraph_field_id FROM module_lbf_statement_forms WHERE form_id = ?",
                'Deadlock found',
                sqlError: 'Deadlock found',
            );
            $this->sql->queue[] = ['id' => 5];
            $this->expectException(\OpenEMR\Common\Database\SqlQueryException::class);
            $catalog->protectedParagraphField('LBFecho');
        }
    }
}
