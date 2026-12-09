<?php

/**
 * Isolated tests for EraCheckPosting: check references and the per-request state
 * that keeps a re-posted ERA check from being posted twice.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\EraCheckPosting;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class EraCheckPostingTest extends TestCase
{
    #[Test]
    public function referencesCoverEraAndManualPostings(): void
    {
        $this->assertSame(['EFT12345', 'ePay - EFT12345'], EraCheckPosting::references('EFT12345'));
    }

    #[Test]
    public function aReusedSessionIsReportedOnce(): void
    {
        $run = new EraCheckPosting('9902');
        $this->assertNull($run->takeReusedSession('EFT12345', '20261020'));

        $run->reuseSession('EFT12345', '20261020', 41);
        $this->assertNull($run->takeReusedSession('EFT12345', '20261021'), 'Another date is another check');
        $this->assertSame(41, $run->takeReusedSession('EFT12345', '20261020'));
        $this->assertNull($run->takeReusedSession('EFT12345', '20261020'));
    }

    #[Test]
    public function theSameNumberOnTwoDatesKeepsASessionForEach(): void
    {
        $run = new EraCheckPosting('9902');
        $this->assertSame(0, $run->sessionFor('REUSED', '20261020'));

        $run->postTo('REUSED', '20261020', 41);
        $run->postTo('REUSED', '20261021', 42);

        $this->assertSame(41, $run->sessionFor('REUSED', '20261020'), 'The later check did not take over the claims of the first');
        $this->assertSame(42, $run->sessionFor('REUSED', '20261021'));
        $this->assertSame(0, $run->sessionFor('REUSED', '20261022'));
        $this->assertSame([['REUSED', 41], ['REUSED', 42]], $run->sessions());
    }

    #[Test]
    public function aCheckListedTwiceHasOneSessionAndNoneIsKeptWithoutOne(): void
    {
        $run = new EraCheckPosting('9902');
        $run->postTo('EFT1', '20261020', 7);
        $run->postTo('EFT1', '20261020', 7);
        // WITHOUT UPDATE creates no session.
        $run->postTo('EFT2', '20261020', 0);

        $this->assertSame([['EFT1', 7]], $run->sessions());
        $this->assertSame(0, $run->sessionFor('EFT2', '20261020'));
    }

    #[Test]
    public function aCheckIsChosenByNumberAndDate(): void
    {
        $name = EraCheckPosting::selectionName('EFT 12.345', '20261020');

        $this->assertMatchesRegularExpression('/^chk[0-9a-f]{40}$/', $name, 'Nothing PHP would rewrite in a request name');
        $this->assertSame($name, EraCheckPosting::selectionName('EFT 12.345', '20261020'));
        $this->assertNotSame($name, EraCheckPosting::selectionName('EFT 12.345', '20261021'), 'Another date is another check');
        $this->assertNotSame($name, EraCheckPosting::selectionName('EFT_12.345', '20261020'), 'A space is not an underscore');
        $this->assertSame($name, EraCheckPosting::selectionName('eft 12.345 ', '20261020'), 'As the lock: case and trailing spaces apart');
    }

    #[Test]
    public function aPendedLineStaysPendingUntilALaterClaimPaymentAnswersIt(): void
    {
        $run = new EraCheckPosting('9902');
        $this->assertSame(0, $run->pendedLineCount(5, 501, 1));

        $run->recordClaimPayment(5, 501, 1, ['92015'], ['92014']);
        $this->assertSame(1, $run->pendedLineCount(5, 501, 1));

        $run->recordClaimPayment(5, 501, 1, [], ['92014']);
        $this->assertSame(1, $run->pendedLineCount(5, 501, 1), 'Another code does not settle it');

        $run->recordClaimPayment(5, 501, 1, [], ['92015']);
        $this->assertSame(0, $run->pendedLineCount(5, 501, 1));
    }

    #[Test]
    public function linesWithTheSameCodeAreCountedNotMerged(): void
    {
        $run = new EraCheckPosting('9902');
        // Two 92014 lines on one CLP: one pended, one paid. The paid one doesn't settle its twin.
        $run->recordClaimPayment(5, 501, 1, ['92014'], ['92014']);
        $this->assertSame(1, $run->pendedLineCount(5, 501, 1));

        // Two pended 92014 lines; a later CLP answers one of them.
        $run->recordClaimPayment(5, 501, 1, ['92014'], []);
        $this->assertSame(2, $run->pendedLineCount(5, 501, 1));
        $run->recordClaimPayment(5, 501, 1, [], ['92014']);
        $this->assertSame(1, $run->pendedLineCount(5, 501, 1));
    }

    #[Test]
    public function pendsAreKeptPerClaimAndLevel(): void
    {
        $run = new EraCheckPosting('9902');
        $run->recordClaimPayment(5, 501, 2, ['92015'], []);

        $this->assertSame(0, $run->pendedLineCount(5, 501, 1), 'Another level');
        $this->assertSame(0, $run->pendedLineCount(5, 502, 2), 'Another encounter');
        $this->assertSame(1, $run->pendedLineCount(5, 501, 2));
    }

    #[Test]
    public function oneInstancePerRequest(): void
    {
        $request = new Request(['InsId' => '9902']);
        $run = EraCheckPosting::forRequest($request);
        $run->reuseSession('EFT1', '', 7);

        $this->assertSame($run, EraCheckPosting::forRequest($request));
        $this->assertNotSame($run, EraCheckPosting::forRequest(new Request(['InsId' => '9902'])));
        $this->assertSame(7, EraCheckPosting::forRequest($request)->takeReusedSession('EFT1', ''));
    }
}
