<?php

/**
 * Isolated test: the baselined calls that start or end a transaction other
 * than through QueryUtils::inTransaction() only go down.
 *
 * PHPStan already fails on a new call, but regenerating the baseline would
 * quietly accept it, and a baseline entry counts every call with the same
 * message in a file, so capping entries would not stop a second call being
 * added beside a first. This caps the calls.
 *
 * @see \OpenEMR\PHPStan\Rules\ForbiddenTransactionControlRule
 * @see https://github.com/openemr/openemr/issues/15656
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\PHPStan;

use PHPUnit\Framework\TestCase;

final class TransactionControlBaselineCapIsolatedTest extends TestCase
{
    /** Lower this when a change removes calls; never raise it. */
    private const CAP = 121;

    private const BASELINE = __DIR__ . '/../../../../.phpstan/baseline/openemr.transactionControl.php';

    public function testTheBaselinedCallsDoNotGrow(): void
    {
        $calls = self::baselinedCalls();

        $this->assertLessThanOrEqual(
            self::CAP,
            $calls,
            sprintf(
                "The baseline has %d calls that start or end a transaction on their own, above the cap of %d.\n"
                    . 'Use QueryUtils::inTransaction() in the new code instead of raising the cap.',
                $calls,
                self::CAP
            )
        );
        $this->assertSame(
            self::CAP,
            $calls,
            sprintf(
                "The baseline has %d calls that start or end a transaction on their own, below the cap of %d.\n"
                    . 'Lower CAP in %s to %d.',
                $calls,
                self::CAP,
                basename(__FILE__),
                $calls
            )
        );
    }

    private static function baselinedCalls(): int
    {
        if (!file_exists(self::BASELINE)) {
            return 0;
        }
        $baseline = require self::BASELINE;
        self::assertIsArray($baseline);
        $parameters = $baseline['parameters'] ?? null;
        self::assertIsArray($parameters);
        $entries = $parameters['ignoreErrors'] ?? null;
        self::assertIsArray($entries);
        $calls = 0;
        foreach ($entries as $entry) {
            self::assertIsArray($entry);
            self::assertIsInt($entry['count'] ?? null);
            $calls += $entry['count'];
        }

        return $calls;
    }
}
