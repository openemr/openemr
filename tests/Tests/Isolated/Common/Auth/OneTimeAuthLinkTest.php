<?php

/**
 * OneTimeAuthLinkTest.
 *
 * Covers the raw (unescaped) portal token link builder shared by OneTimeAuth and
 * the portal account emails. Regression guard for issue #16487: the site address
 * must NOT be HTML-escaped while the URL is built; escaping belongs at the output
 * sink only. Re-adding attr() to buildTokenLink fails the exact-string assertions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2023 - 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use OpenEMR\Common\Auth\OneTimeAuth;
use PHPUnit\Framework\TestCase;

final class OneTimeAuthLinkTest extends TestCase
{
    private const TOKEN = 'aB3xY9tOkEn0123';

    public function testIssue16487AddressWithAmpersandStaysRaw(): void
    {
        $link = OneTimeAuth::buildTokenLink(
            'https://emr.example.com/portal/index.php?site=x&y=z',
            'forward_email_verify',
            self::TOKEN,
            'x'
        );

        $this->assertSame(
            'https://emr.example.com/portal/index.php?site=x&y=z&forward_email_verify=aB3xY9tOkEn0123&site=x',
            $link
        );
        $this->assertStringNotContainsString('&amp;', $link);
    }

    public function testUsesQuestionMarkWhenNoQueryPresent(): void
    {
        $link = OneTimeAuth::buildTokenLink('https://emr.example.com/portal', 'service_auth', self::TOKEN, 'default');
        $this->assertSame('https://emr.example.com/portal?service_auth=aB3xY9tOkEn0123&site=default', $link);
    }

    public function testUsesAmpersandWhenQueryAlreadyPresent(): void
    {
        $link = OneTimeAuth::buildTokenLink('https://emr.example.com/portal?site=default', 'service_auth', self::TOKEN, 'default');
        $this->assertSame('https://emr.example.com/portal?site=default&service_auth=aB3xY9tOkEn0123&site=default', $link);
    }

    public function testOmitsSiteWhenAppendSiteIsFalse(): void
    {
        $link = OneTimeAuth::buildTokenLink('https://emr.example.com/portal?site=default', 'forward', self::TOKEN, 'default', false);
        $this->assertSame('https://emr.example.com/portal?site=default&forward=aB3xY9tOkEn0123', $link);
    }

    public function testRfc3986EncodesBase64LikeTokenCharacters(): void
    {
        $link = OneTimeAuth::buildTokenLink('https://emr.example.com/portal', 'service_auth', 'a+b/c', 'default');
        $this->assertSame('https://emr.example.com/portal?service_auth=a%2Bb%2Fc&site=default', $link);
    }

    public function testAccountLibConditionalSiteSemantics(): void
    {
        // site_id already in the address -> account.lib else branch (appendSite=false)
        $addr = 'https://emr.example.com/portal/index.php?site=default';
        $link = OneTimeAuth::buildTokenLink($addr, 'forward', self::TOKEN, 'default', stripos($addr, 'default') === false);
        $this->assertSame('https://emr.example.com/portal/index.php?site=default&forward=aB3xY9tOkEn0123', $link);

        // site_id absent -> account.lib if branch (appendSite=true)
        $addr2 = 'https://emr.example.com/portal/index.php';
        $link2 = OneTimeAuth::buildTokenLink($addr2, 'forward_email_verify', self::TOKEN, 'default', stripos($addr2, 'default') === false);
        $this->assertSame('https://emr.example.com/portal/index.php?forward_email_verify=aB3xY9tOkEn0123&site=default', $link2);
    }

    public function testHtmlSpecialCharactersInAddressAreNotEscaped(): void
    {
        $link = OneTimeAuth::buildTokenLink('https://emr.example.com/telehealth/index.php?site=x&n=<img src=x>', 'service_auth', self::TOKEN, 'x');
        $this->assertStringContainsString('&n=<img src=x>', $link);
        $this->assertStringNotContainsString('&lt;', $link);
        $this->assertStringNotContainsString('&amp;', $link);
    }
}
