<?php

/**
 * How each way of sending statements is written in the statement log.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\Statement;

use OpenEMR\Billing\Statement\StatementDelivery;
use PHPUnit\Framework\TestCase;

final class StatementDeliveryTest extends TestCase
{
    public function testPrintedDownloadedAndPdfStatementsAreLoggedAsMailed(): void
    {
        $methods = [];
        foreach (StatementDelivery::cases() as $delivery) {
            $methods[$delivery->name] = $delivery->logMethod();
        }

        $this->assertSame(
            ['Print' => 'mail', 'Download' => 'mail', 'Pdf' => 'mail', 'Email' => 'email', 'Portal' => 'portal'],
            $methods
        );
    }
}
