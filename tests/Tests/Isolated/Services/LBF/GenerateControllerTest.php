<?php

/**
 * Generate screen form-choice filtering.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\LBF {

    use OpenEMR\Services\LBF\Controller\GenerateController;
    use OpenEMR\Services\LBF\LayoutCatalog;
    use OpenEMR\Services\LBF\StatementEngine;
    use PHPUnit\Framework\TestCase;

    final class GenerateControllerTest extends TestCase
    {
        /**
         * An instance-only request must not keep forms the patient does not have.
         */
        public function testLimitFormsToPatientDropsFormsThePatientDoesNotHave(): void
        {
            $choices = [
                ['form_id' => 'LBFecho', 'title' => 'Echo'],
                ['form_id' => 'LBFnuc', 'title' => 'Nuc'],
            ];
            [$kept, $formId, $instanceId] = GenerateController::limitFormsToPatient(
                $choices,
                ['LBFecho'],
                'LBFnuc',
                12
            );
            $this->assertSame(['LBFecho'], array_column($kept, 'form_id'));
            $this->assertSame('', $formId);
            $this->assertSame(0, $instanceId);
        }

        /**
         * Keep the selected form when the patient has that layout.
         */
        public function testLimitFormsToPatientKeepsAFormThePatientHas(): void
        {
            $choices = [
                ['form_id' => 'LBFecho', 'title' => 'Echo'],
                ['form_id' => 'LBFnuc', 'title' => 'Nuc'],
            ];
            [$kept, $formId, $instanceId] = GenerateController::limitFormsToPatient(
                $choices,
                ['LBFecho', 'LBFnuc'],
                'LBFnuc',
                12
            );
            $this->assertCount(2, $kept);
            $this->assertSame('LBFnuc', $formId);
            $this->assertSame(12, $instanceId);
        }

        /**
         * A save is current only when the generated proposal is unchanged.
         */
        public function testProposalIsCurrentOnlyWhenTheGeneratedTextMatches(): void
        {
            $same = ['EF is mildly reduced.'];
            $this->assertTrue(GenerateController::proposalIsCurrent(
                GenerateController::proposalBaseline($same),
                $same
            ));
            $this->assertFalse(GenerateController::proposalIsCurrent(
                GenerateController::proposalBaseline($same),
                ['EF is normal.']
            ));
            $this->assertFalse(GenerateController::proposalIsCurrent('', ['EF is mildly reduced.']));
            $this->assertNotSame(
                GenerateController::proposalBaseline(['Stable.', 'Review advised.']),
                GenerateController::proposalBaseline(['Stable. Review advised.'])
            );
        }

        /**
         * A posted digest matches the proposal, and a CRLF copy of the text still matches.
         */
        public function testProposalBaselineIgnoresLineEndings(): void
        {
            $proposal = ["EF is mildly reduced.\nFollow-up advised."];
            $this->assertTrue(GenerateController::proposalIsCurrent(
                GenerateController::proposalBaseline($proposal),
                ["EF is mildly reduced.\r\nFollow-up advised."]
            ));
            $same = ["EF is mildly reduced."];
            $fingerprint = strlen("EF is mildly reduced.") . ":EF is mildly reduced.";
            $this->assertTrue(GenerateController::proposalIsCurrent($fingerprint, $same));
            $this->assertFalse(GenerateController::proposalIsCurrent(
                GenerateController::proposalBaseline($proposal),
                ['EF is normal.']
            ));
        }

        /**
         * The editor keeps the note and adds a generated sentence once.
         */
        public function testEditorParagraphKeepsTheNoteAndAddsANewSentence(): void
        {
            $text = GenerateController::editorParagraph('Mild note.', 'EF is mildly reduced.');
            $this->assertSame('Mild note. EF is mildly reduced.', $text);
            $this->assertSame($text, GenerateController::editorParagraph($text, 'EF is mildly reduced.'));
            $again = GenerateController::editorParagraph("Discussed risks, etc.", 'Follow-up advised.');
            $this->assertStringContainsString('Follow-up advised.', $again);
            $this->assertSame(
                $again,
                GenerateController::editorParagraph($again, 'Follow-up advised.')
            );
            $fromEmpty = GenerateController::editorParagraph('', "Discussed risks, etc.\nFollow-up advised.");
            $this->assertSame("Discussed risks, etc.\nFollow-up advised.", $fromEmpty);
            $this->assertSame(
                $fromEmpty,
                GenerateController::editorParagraph($fromEmpty, "Discussed risks, etc.\nFollow-up advised.")
            );
            $asked = GenerateController::editorParagraph('Pulmonary embolism?', 'Pulmonary embolism.');
            $this->assertStringContainsString('Pulmonary embolism?', $asked);
            $this->assertStringContainsString('Pulmonary embolism.', $asked);
        }

        /**
         * No generated sentence leaves the note unchanged.
         */
        public function testEditorParagraphLeavesTheNoteWhenNothingWasGenerated(): void
        {
            $this->assertSame('Mild note.', GenerateController::editorParagraph('Mild note.', ''));
            $this->assertSame('EF is normal.', GenerateController::editorParagraph('', 'EF is normal.'));
        }

        /**
         * A patient with no eligible forms sees an empty list.
         */
        public function testLimitFormsToPatientClearsEverythingWhenThePatientHasNone(): void
        {
            $choices = [
                ['form_id' => 'LBFecho', 'title' => 'Echo'],
            ];
            [$kept, $formId, $instanceId] = GenerateController::limitFormsToPatient(
                $choices,
                [],
                'LBFecho',
                4
            );
            $this->assertSame([], $kept);
            $this->assertSame('', $formId);
            $this->assertSame(0, $instanceId);
        }

        /**
         * An empty layout rule does not add a write check.
         */
        public function testLayoutWriteDecisionAllowsAnOpenLayout(): void
        {
            $this->assertTrue(GenerateController::layoutWriteDecision('', false, false));
        }

        /**
         * A super user follows the layout form and is allowed.
         */
        public function testLayoutWriteDecisionAllowsASuperUser(): void
        {
            $this->assertTrue(GenerateController::layoutWriteDecision('patients|demo', true, false));
        }

        /**
         * Anyone else needs write on the layout rule.
         */
        public function testLayoutWriteDecisionRequiresWriteOnTheLayout(): void
        {
            $this->assertFalse(GenerateController::layoutWriteDecision('patients|demo', false, false));
            $this->assertTrue(GenerateController::layoutWriteDecision('patients|demo', false, true));
        }

        /**
         * Storing a paragraph needs encounter-notes write and layout write.
         */
        public function testMaySaveParagraphRequiresNotesWrite(): void
        {
            $this->assertFalse(GenerateController::maySaveParagraph(false, true));
            $this->assertFalse(GenerateController::maySaveParagraph(true, false));
            $this->assertTrue(GenerateController::maySaveParagraph(true, true));
        }

        public function testAnInactiveLayoutIsRefusedBeforeItsAccessRule(): void
        {
            $this->assertFalse(GenerateController::activeLayoutMayBeWritten(false, '', true, true));
            $this->assertFalse(GenerateController::activeLayoutMayBeWritten(false, 'patients|demo', true, true));
            $this->assertTrue(GenerateController::activeLayoutMayBeWritten(true, '', false, false));
        }

        /**
         * Any-encounter notes open every encounter. Own notes do not.
         */
        public function testEncounterVisibleFollowsTheEncounterList(): void
        {
            $this->assertTrue(GenerateController::encounterVisible(true, false, 'other', 'drwho', true));
            $this->assertTrue(GenerateController::encounterVisible(false, true, 'drwho', 'drwho', true));
            $this->assertFalse(GenerateController::encounterVisible(false, true, 'other', 'drwho', true));
            $this->assertFalse(GenerateController::encounterVisible(true, true, 'drwho', 'drwho', false));
            $this->assertFalse(GenerateController::encounterVisible(false, true, '', 'drwho', true));
        }

        /**
         * Writing someone else's encounter needs permission to write any encounter.
         */
        public function testEncounterWritableFollowsTheAuthor(): void
        {
            $this->assertTrue(GenerateController::encounterWritable(true, false, 'other', 'drwho'));
            $this->assertTrue(GenerateController::encounterWritable(false, true, 'drwho', 'drwho'));
            $this->assertFalse(GenerateController::encounterWritable(false, true, 'other', 'drwho'));
            $this->assertFalse(GenerateController::encounterWritable(false, false, 'drwho', 'drwho'));
            $this->assertFalse(GenerateController::encounterWritable(false, true, '', 'drwho'));
        }

        /**
         * A category rule needs both sides. A blank rule is not a rule.
         */
        public function testCategoryRuleRejectsAPartialSpec(): void
        {
            $this->assertNull(GenerateController::categoryRule(''));
            $this->assertFalse(GenerateController::categoryRule('patients'));
            $this->assertFalse(GenerateController::categoryRule('patients|'));
            $this->assertFalse(GenerateController::categoryRule('|demo'));
            $this->assertSame(
                ['section' => 'patients', 'value' => 'demo'],
                GenerateController::categoryRule('patients|demo')
            );
        }

        /**
         * A save is current only when the stored paragraph still matches the loaded hash.
         */
        public function testParagraphIsCurrentMatchesTheLoadedText(): void
        {
            $stored = "Mild note.\nEF is mildly reduced.";
            $baseline = GenerateController::paragraphBaseline(4, 'summary_a', $stored);
            $this->assertTrue(GenerateController::paragraphIsCurrent($baseline, 4, 'summary_a', $stored));
            $this->assertFalse(GenerateController::paragraphIsCurrent($baseline, 4, 'summary_a', $stored . ' more'));
            $this->assertFalse(GenerateController::paragraphIsCurrent($baseline, 4, 'summary_b', $stored));
            $this->assertFalse(GenerateController::paragraphIsCurrent($baseline, 9, 'summary_a', $stored));
            $this->assertFalse(GenerateController::paragraphIsCurrent('', 4, 'summary_a', $stored));
        }

        public function testCategorySpecAllowsAnOpenCategory(): void
        {
            $this->assertTrue(GenerateController::categorySpecAllows('', false));
            $this->assertTrue(GenerateController::categorySpecAllows('encounters|notes', true));
            $this->assertFalse(GenerateController::categorySpecAllows('encounters|notes', false));
        }

        public function testStoresInLayoutRejectsEncounterAttributes(): void
        {
            $this->assertTrue(LayoutCatalog::storesInLayout(''));
            $this->assertTrue(LayoutCatalog::storesInLayout('F'));
            $this->assertFalse(LayoutCatalog::storesInLayout('E'));
            $this->assertFalse(LayoutCatalog::storesInLayout('D'));
            $this->assertFalse(LayoutCatalog::storesInLayout('H'));
        }


        /**
         * A changed measurement does not match the posted hash.
         */
        public function testMeasurementBaselineChangesWithTheValue(): void
        {
            $first = GenerateController::measurementBaseline(['ef' => '55']);
            $this->assertTrue(GenerateController::measurementsAreCurrent($first, ['ef' => '55']));
            $this->assertFalse(GenerateController::measurementsAreCurrent($first, ['ef' => '40']));
            $joined = GenerateController::measurementBaseline(['a' => "note\nb\n15"]);
            $split = GenerateController::measurementBaseline(['a' => 'note', 'b' => '15']);
            $this->assertNotSame($joined, $split);
        }

        /**
         * A busy lock keeps the submitted draft. A stale save shows the stored paragraph.
         */
        public function testTextareaKeepsARetryableDraft(): void
        {
            $this->assertSame(
                'Typed.',
                GenerateController::textareaAfterSave('Stored.', 'Proposed.', 'Typed.', false, true)
            );
            $this->assertSame(
                'Stored. Proposed.',
                GenerateController::textareaAfterSave('Stored.', 'Proposed.', 'Typed.', false, false)
            );
        }

        /**
         * A later measurement gets its own sentence. The saved page must not
         * keep the proposal from the value it replaced.
         */
        public function testActionsFollowTheMeasurementsJustRead(): void
        {
            $rules = [
                [
                    'form_id' => 'LBFecho',
                    'source_field_id' => 'ef',
                    'op' => 'band',
                    'min_value' => '50',
                    'max_value' => '70',
                    'min_inclusive' => 1,
                    'max_inclusive' => 1,
                    'statement_text' => 'EF is normal.',
                    'enabled' => 1,
                ],
                [
                    'form_id' => 'LBFecho',
                    'source_field_id' => 'ef',
                    'op' => 'band',
                    'min_value' => '30',
                    'max_value' => '49',
                    'min_inclusive' => 1,
                    'max_inclusive' => 1,
                    'statement_text' => 'EF is reduced.',
                    'enabled' => 1,
                ],
            ];
            $engine = new StatementEngine();
            $normal = GenerateController::actionsForValues($engine, 'LBFecho', ['ef' => '55'], $rules, null);
            $reduced = GenerateController::actionsForValues($engine, 'LBFecho', ['ef' => '40'], $rules, null);
            $this->assertSame('EF is normal.', $normal[0]['sentence']);
            $this->assertSame('EF is reduced.', $reduced[0]['sentence']);
        }

        public function testRulesWithListsDropsRulesWhoseSourceFieldIsMissingFromMetadata(): void
        {
            $controller = (new \ReflectionClass(GenerateController::class))->newInstanceWithoutConstructor();
            $method = new \ReflectionMethod(GenerateController::class, 'rulesWithLists');
            $resolved = $method->invoke(
                $controller,
                [
                    ['source_field_id' => 'ef', 'statement_text' => 'Kept'],
                    ['source_field_id' => 'deleted_field', 'statement_text' => 'Dropped'],
                ],
                [
                    'ef' => ['list_id' => 'ef_list', 'data_type' => 1],
                ]
            );
            $this->assertIsArray($resolved);
            $this->assertCount(1, $resolved);
            $first = $resolved[0];
            $this->assertIsArray($first);
            $this->assertSame('ef', $first['source_field_id']);
            $this->assertSame('ef_list', $first['source_list_id']);
        }

        public function testMeasurementBaselineHandlesAllDigitFieldIds(): void
        {
            $baseline = GenerateController::measurementBaseline(['123' => 'x']);
            $this->assertSame(64, strlen($baseline));
            $this->assertTrue(GenerateController::measurementsAreCurrent($baseline, ['123' => 'x']));
        }

        public function testMeasurementBaselineUsesStringKeyOrderForNumericEquivalents(): void
        {
            $a = GenerateController::measurementBaseline(['1' => 'alpha', '01' => 'beta']);
            $b = GenerateController::measurementBaseline(['01' => 'beta', '1' => 'alpha']);
            $this->assertSame($a, $b);
        }

        public function testRulesWithListsDropsRulesWhoseSecondSourceFieldIsInactive(): void
        {
            $controller = (new \ReflectionClass(GenerateController::class))->newInstanceWithoutConstructor();
            $method = new \ReflectionMethod(GenerateController::class, 'rulesWithLists');
            $resolved = $method->invoke(
                $controller,
                [
                    ['source_field_id' => 'num', 'source_field_id_2' => 'den', 'statement_text' => 'Kept'],
                    ['source_field_id' => 'num', 'source_field_id_2' => 'inactive_den', 'statement_text' => 'Dropped'],
                ],
                [
                    'num' => ['list_id' => '', 'data_type' => 1],
                    'den' => ['list_id' => '', 'data_type' => 1],
                ]
            );
            $this->assertIsArray($resolved);
            $this->assertCount(1, $resolved);
        }
    }
}
