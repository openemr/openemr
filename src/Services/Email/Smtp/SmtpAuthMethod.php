<?php

/**
 * How OpenEMR signs in to the SMTP server
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Email\Smtp;

/**
 * Backed because the value is stored in the SMTP_AUTH_METHOD global.
 */
enum SmtpAuthMethod: string
{
    /** SMTP AUTH with SMTP_USER and SMTP_PASS */
    case Password = 'password';

    /** SASL XOAUTH2 with a Microsoft Entra app (client credentials flow) */
    case MicrosoftOAuth = 'microsoft_oauth';

    public const GLOBAL_NAME = 'SMTP_AUTH_METHOD';

    /**
     * An unset or unknown value means password sign-in, which is what every
     * site had before the setting existed.
     */
    public static function fromSetting(string $value): self
    {
        return self::tryFrom($value) ?? self::Password;
    }
}
