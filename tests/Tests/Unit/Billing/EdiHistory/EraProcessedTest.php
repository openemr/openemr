<?php

/**
 * The EDI History page tells whether an 835 payment has been posted, and shows its trace number
 * as text.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Unit\Billing\EdiHistory;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\HttpRestRequest;
use PHPUnit\Framework\TestCase;

final class EraProcessedTest extends TestCase
{
    private const TRACE = 'FIXTURE<b>7</b>&1';

    private ?HttpRestRequest $priorRequest = null;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../../../../library/edihistory/edih_io.php';
    }

    protected function setUp(): void
    {
        $this->priorRequest = CurrentRequest::has() ? CurrentRequest::get() : null;
        CurrentRequest::set(new HttpRestRequest(['tracecheck' => self::TRACE]));
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM ar_session WHERE reference = ?', ['ePay - ' . self::TRACE]);
        if ($this->priorRequest === null) {
            CurrentRequest::reset();
        } else {
            CurrentRequest::set($this->priorRequest);
        }
    }

    public function testAPostedPaymentIsShownAsText(): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO ar_session (payer_id, user_id, reference, pay_total, global_amount, payment_type, description, adjustment_code, post_to_date, patient_id, payment_method)'
            . " VALUES (0, 0, ?, 12.50, 0, 'insurance', '', 'insurance_payment', '2026-01-01', 0, 'electronic')",
            ['ePay - ' . self::TRACE],
        );

        self::assertSame(
            'trace ePay - FIXTURE&lt;b&gt;7&lt;/b&gt;&amp;1 total $12.50 fully allocated',
            edih_disp_era_processed(),
        );
    }

    public function testAPaymentThatIsNotPostedIsShownAsText(): void
    {
        self::assertSame('trace FIXTURE&lt;b&gt;7&lt;/b&gt;&amp;1 not posted', edih_disp_era_processed());
    }
}
