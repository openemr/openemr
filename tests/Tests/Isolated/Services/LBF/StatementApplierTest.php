<?php

/**
 * Appending a generated sentence onto an existing paragraph.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\LBF {
    use OpenEMR\Services\LBF\StatementApplier;
    use PHPUnit\Framework\TestCase;

    final class StatementApplierTest extends TestCase
    {
        /**
         * A closing curly quote still ends the sentence, so the next one is not glued on with a second period.
         */
        public function testAppendKeepsACurlyClosingQuoteAsTheSentenceEnd(): void
        {
            $applier = new StatementApplier();
            $out = $applier->apply(
                ['note' => "\u{201C}Stable.\u{201D}"],
                [],
                'append',
                'note',
                'Review advised.'
            );
            $this->assertSame("\u{201C}Stable.\u{201D} Review advised.", $out['note']);
            $paren = $applier->apply(
                ['note' => '(Stable.)'],
                [],
                'append',
                'note',
                'Review advised.'
            );
            $this->assertSame('(Stable.) Review advised.', $paren['note']);
            $again = $applier->apply(
                $paren,
                [],
                'append',
                'note',
                'Review advised.'
            );
            $this->assertSame('(Stable.) Review advised.', $again['note']);
        }

        /**
         * Two findings stay separate until a duplicate is dropped.
         * An abbreviation must not glue the next finding onto the first.
         */
        public function testAppendDropsADuplicateFindingAfterAnAbbreviation(): void
        {
            $applier = new StatementApplier();
            $out = $applier->apply(
                ['note' => 'Follow-up advised.'],
                [
                    ['sentence' => 'Discussed risks, etc.'],
                    ['sentence' => 'Follow-up advised.'],
                ],
                'append',
                'note'
            );
            $this->assertSame('Follow-up advised. Discussed risks, etc.', $out['note']);
        }

        /**
         * A line break inside one finding is not a sentence boundary.
         */
        public function testACompleteFindingStaysWholeAfterSaveAndReopen(): void
        {
            $applier = new StatementApplier();
            $first = $applier->apply(
                ['note' => ''],
                [['sentence' => 'Stable. Review advised.']],
                'append',
                'note'
            );
            $this->assertSame('Stable. Review advised.', $first['note']);
            $again = $applier->apply(
                $first,
                [['sentence' => 'Stable. Review advised.']],
                'append',
                'note'
            );
            $this->assertSame('Stable. Review advised.', $again['note']);
        }

        public function testAppendKeepsAMultilineFindingTogether(): void
        {
            $applier = new StatementApplier();
            $out = $applier->apply(
                ['note' => 'No.'],
                [
                    ['sentence' => "No\nstenosis."],
                ],
                'append',
                'note'
            );
            $this->assertSame("No. No\nstenosis.", $out['note']);
        }

        public function testAppendTreatsWhitespaceOnlyParagraphAsEmpty(): void
        {
            $applier = new StatementApplier();
            $out = $applier->apply(
                ['note' => "   \n "],
                [
                    ['sentence' => 'Normal sinus rhythm.'],
                ],
                'append',
                'note'
            );
            $this->assertSame('Normal sinus rhythm.', $out['note']);
        }

        public function testAppendTextTreatsWhitespaceOnlyParagraphAsEmpty(): void
        {
            $applier = new StatementApplier();
            $out = $applier->apply(
                ['summary' => '   '],
                [],
                'append',
                'summary',
                'Normal sinus rhythm.'
            );
            $this->assertSame('Normal sinus rhythm.', $out['summary']);
        }

        public function testAppendDoesNotSplitUnpunctuatedInternalLineBreakIntoDuplicateCandidate(): void
        {
            $applier = new StatementApplier();
            $out = $applier->apply(
                ['note' => "No\nstenosis."],
                [
                    ['sentence' => 'Stenosis.'],
                ],
                'append',
                'note'
            );
            $this->assertSame("No\nstenosis. Stenosis.", $out['note']);
        }

        public function testAppendStillDeduplicatesAcrossAbbreviationLineBreak(): void
        {
            $applier = new StatementApplier();
            $out = $applier->apply(
                ['note' => "See Fig.\nStenosis."],
                [
                    ['sentence' => 'Stenosis.'],
                ],
                'append',
                'note'
            );
            $this->assertSame("See Fig.\nStenosis.", $out['note']);
        }

        public function testAppendDoesNotSplitMidSentenceAbbreviationFollowedByLowercase(): void
        {
            $applier = new StatementApplier();
            $out = $applier->apply(
                ['note' => "No approx.\nstenosis."],
                [
                    ['sentence' => 'Stenosis.'],
                ],
                'append',
                'note'
            );
            $this->assertSame("No approx.\nstenosis. Stenosis.", $out['note']);
        }
    }
}
