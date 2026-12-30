<?php

/**
 * Isolated tests for who a Collections Report invoice is due from.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\CollectionsReportPayers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CollectionsReportPayersTest extends TestCase
{
    private const MEDICARE = 11;
    private const MEDEX = 22;
    private const TRICARE = 33;

    /**
     * @return array<string, array{list<int>, int, int, int, int, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invoiceProvider(): array
    {
        $two = [self::MEDICARE, self::MEDEX];
        $three = [self::MEDICARE, self::MEDEX, self::TRICARE];
        return [
            // payers on file, last level closed, statements sent => dunning count, due level, due payer
            'new invoice is due from the primary' => [$two, 0, 0, -2, 1, self::MEDICARE],
            'primary closed: due from the secondary' => [$two, 1, 0, -1, 2, self::MEDEX],
            'secondary closed: due from the tertiary' => [$three, 2, 0, -1, 3, self::TRICARE],
            'all insurance closed, no statement yet' => [$two, 2, 0, 0, 0, 0],
            'all insurance closed, two statements sent' => [$two, 2, 2, 2, 0, 0],
            'self pay with a statement' => [[], 0, 1, 1, 0, 0],
            'moved back to the primary after a statement' => [$two, 0, 1, -2, 1, self::MEDICARE],
            'moved back to the secondary after three statements' => [$two, 1, 3, -1, 2, self::MEDEX],
            'closed past the plans on file' => [[self::MEDICARE], 3, 0, 0, 0, 0],
            'level below zero after a deleted payment: due from the primary' => [$two, -1, 0, -2, 1, self::MEDICARE],
            'self pay, level below zero, no statement yet' => [[], -1, 0, 0, 0, 0],
            'self pay with a statement, level below zero' => [[], -1, 1, 1, 0, 0],
        ];
    }

    /**
     * @param list<int> $payerIds
     */
    #[Test]
    #[DataProvider('invoiceProvider')]
    public function whoTheInvoiceIsDueFrom(
        array $payerIds,
        int $lastLevelClosed,
        int $statementCount,
        int $dunningCount,
        int $duePosition,
        int $duePayerId,
    ): void {
        $payers = new CollectionsReportPayers($payerIds, $lastLevelClosed, $statementCount);

        $this->assertSame($dunningCount, $payers->dunningCount());
        $this->assertSame($duePosition, $payers->duePosition());
        $this->assertSame($duePayerId, $payers->duePayerId());
    }

    /**
     * @return array<string, array{list<int>, int, int, bool, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function payerFilterProvider(): array
    {
        $two = [self::MEDICARE, self::MEDEX];
        return [
            // payers on file, last level closed, chosen payer, due only => level matched
            'Due Ins: the plan due matches at its level' => [$two, 1, self::MEDEX, true, 2],
            'Due Ins: the primary, closed, does not match' => [$two, 1, self::MEDICARE, true, 0],
            'Due Ins: nothing matches once insurance is closed' => [$two, 2, self::MEDEX, true, 0],
            'elsewhere: the secondary matches whoever it is due from' => [$two, 0, self::MEDEX, false, 2],
            'elsewhere: the primary matches after insurance is closed' => [$two, 2, self::MEDICARE, false, 1],
            'elsewhere: a payer not on the invoice does not match' => [$two, 0, self::TRICARE, false, 0],
            'self pay matches no payer' => [[], 0, self::MEDICARE, false, 0],
            'no payer chosen matches nothing' => [$two, 0, 0, false, 0],
        ];
    }

    /**
     * @param list<int> $payerIds
     */
    #[Test]
    #[DataProvider('payerFilterProvider')]
    public function thePayerFilterFindsThePayerAtItsLevel(
        array $payerIds,
        int $lastLevelClosed,
        int $chosenPayerId,
        bool $dueOnly,
        int $level,
    ): void {
        $payers = new CollectionsReportPayers($payerIds, $lastLevelClosed, 0);

        $this->assertSame($level, $payers->levelOf($chosenPayerId, $dueOnly));
    }

    #[Test]
    public function thePrimaryIsKnownWhoeverTheInvoiceIsDueFrom(): void
    {
        $dueFromSecondary = new CollectionsReportPayers([self::MEDICARE, self::MEDEX], 1, 0);
        $dueFromPatient = new CollectionsReportPayers([self::MEDICARE, self::MEDEX], 2, 4);
        $selfPay = new CollectionsReportPayers([], 0, 0);

        $this->assertSame(self::MEDICARE, $dueFromSecondary->primaryPayerId());
        $this->assertSame(self::MEDICARE, $dueFromPatient->primaryPayerId());
        $this->assertSame(0, $selfPay->primaryPayerId());
    }
}
