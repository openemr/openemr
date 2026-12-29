<?php

/**
 * AppDispatch is abstract and constructs heavy session/ACL state;
 *
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\FaxSMS\Notification;

use OpenEMR\Modules\FaxSMS\Controller\AppDispatch;

/**
 * AppDispatch is abstract and constructs heavy session/ACL state;
 * skip its constructor entirely and only implement the surface the
 * runner actually calls.
 */
class FakeSmsClient extends AppDispatch
{
    public string|\Throwable $sendResult = '';
    public int $sendCalls = 0;

    public function __construct()
    {
        // Skip parent::__construct() — none of its session/crypto setup is needed.
    }

    public function sendSMS(string $toPhone = '', string $subject = '', string $message = '', string $from = ''): mixed
    {
        $this->sendCalls++;
        if ($this->sendResult instanceof \Throwable) {
            throw $this->sendResult;
        }
        return $this->sendResult;
    }

    // Remaining abstract surface — stubs that just satisfy the contract.
    public function authenticate(): string|int|bool
    {
        return true;
    }

    public function sendFax(): string|bool
    {
        return true;
    }

    public function sendEmail(): mixed
    {
        return true;
    }

    public function fetchReminderCount(): string|bool
    {
        return '0';
    }
}
