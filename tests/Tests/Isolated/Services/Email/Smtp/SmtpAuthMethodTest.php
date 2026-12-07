<?php

/**
 * Isolated tests for SmtpAuthMethod
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Email\Smtp;

use OpenEMR\Services\Email\Smtp\SmtpAuthMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SmtpAuthMethodTest extends TestCase
{
    #[DataProvider('settingProvider')]
    public function testFromSetting(string $stored, SmtpAuthMethod $expected): void
    {
        self::assertSame($expected, SmtpAuthMethod::fromSetting($stored));
    }

    /**
     * @return array<string, array{string, SmtpAuthMethod}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function settingProvider(): array
    {
        return [
            'password' => ['password', SmtpAuthMethod::Password],
            'microsoft oauth' => ['microsoft_oauth', SmtpAuthMethod::MicrosoftOAuth],
            'never saved (sites upgraded from before the setting)' => ['', SmtpAuthMethod::Password],
            'unknown value' => ['kerberos', SmtpAuthMethod::Password],
        ];
    }
}
