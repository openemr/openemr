<?php

/**
 * An OAuth access token for SMTP could not be obtained
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Email\Smtp;

use PHPMailer\PHPMailer\Exception as PHPMailerException;

/**
 * Extends PHPMailer's exception so that a token failure during
 * PHPMailer::send() is handled like any other failed SMTP sign-in: send()
 * returns false (or rethrows when the mailer was built with exceptions on)
 * instead of an unrelated exception type escaping to callers that only check
 * the return value.
 */
final class SmtpOAuthException extends PHPMailerException
{
}
