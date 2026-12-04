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
        }
    }
}
