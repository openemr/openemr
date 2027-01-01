<?php

/**
 * Emails phiMail alerts to the practice's return address.
 *
 * @package   OpenEMR
 * @author    EMR Direct <https://www.emrdirect.com/>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2013, 2021 EMR Direct <https://www.emrdirect.com/>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\DirectMessaging;

use OpenEMR\Services\Email\MyMailer;
use PHPMailer\PHPMailer\PHPMailer;

final readonly class PhiMailEmailNotifier implements PhiMailNotifier
{
    private const FROM_NAME = 'phiMail Gateway';

    /** @var \Closure(): PHPMailer */
    private \Closure $newMailer;

    /**
     * @param string $address the practice_return_email_path global, which is both sender and recipient; '' sends nothing
     * @param ?\Closure(): PHPMailer $newMailer builds each message's mailer; defaults to MyMailer
     */
    public function __construct(
        private string $address,
        ?\Closure $newMailer = null,
    ) {
        $this->newMailer = $newMailer ?? static fn(): PHPMailer => new MyMailer();
    }

    /**
     * Send the alert. Delivery is best effort: a failed send is not reported.
     */
    public function notify(string $subject, string $body): void
    {
        if ($this->address === '') {
            return;
        }

        $mail = ($this->newMailer)();
        $mail->From = $this->address;
        $mail->FromName = self::FROM_NAME;
        $mail->Body = $body;
        $mail->Subject = $subject;
        $mail->addAddress($this->address);
        $mail->send();
    }
}
