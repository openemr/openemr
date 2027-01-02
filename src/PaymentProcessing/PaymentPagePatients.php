<?php

/**
 * The patients whose payment page was opened in this session. A payment is saved for one of
 * them, which need not be the patient open now: a card is charged before the payment is saved,
 * and another chart may be opened in between.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2027 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\PaymentProcessing;

use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;

final class PaymentPagePatients
{
    /** One session value per patient, so that two pages loading at once do not drop each other's. */
    private const SESSION_KEY = 'payment_page_patient_';

    private function __construct()
    {
    }

    /**
     * Note that the payment page is being shown for a patient.
     */
    public static function add(int $pid): void
    {
        if ($pid > 0) {
            SessionUtil::setSession(self::SESSION_KEY . $pid, true);
        }
    }

    /**
     * The posted patient id, when the payment page was shown for that patient; otherwise null.
     */
    public static function find(mixed $postedPid): ?int
    {
        $pid = self::parse($postedPid);
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        return $pid !== null && $session->get(self::SESSION_KEY . $pid) === true ? $pid : null;
    }

    /**
     * A posted patient id as a positive whole number, or null.
     */
    public static function parse(mixed $postedPid): ?int
    {
        if (!is_int($postedPid) && !is_string($postedPid)) {
            return null;
        }
        $pid = filter_var($postedPid, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return is_int($pid) ? $pid : null;
    }
}
