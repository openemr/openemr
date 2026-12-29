<?php

/**
 * Stored text is shown as text on the notes, payment and calendar pages.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\QueryString;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Symfony\Component\String\u;

final class StoredTextOutputTest extends TestCase
{
    private const PATIENT = 990412;
    // Short enough for the narrowest column it is stored in (pnotes.message_status, 20 characters)
    private const MARKUP = '"><b data-st>M</b>';
    private const RAW = '<b data-st>';
    private const SHOWN_AS_TEXT = '&lt;b data-st&gt;';

    private string $baseUrl = '';
    private Client $http;
    private string $token = '';
    private int $paymentId = 0;
    private ?string $groupTherapySetting = null;

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        $this->http = new Client(['verify' => false, 'http_errors' => false, 'cookies' => new CookieJar(), 'allow_redirects' => true, 'timeout' => 30]);
        if ($this->http->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            // @codeCoverageIgnoreStart
            // Defensive — CI runs this suite behind Apache or nginx, and the built-in
            // webserver lane skips above, so no CI run reaches this branch.
            $message = 'The stored text output test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
            // @codeCoverageIgnoreEnd
        }

        $this->removeFixtures();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `patient_data` (`pid`, `pubpid`, `fname`, `lname`, `DOB`, `phone_home`, `phone_biz`) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [self::PATIENT, (string) self::PATIENT, 'Stored', 'Text', '1980-01-01', self::MARKUP, self::MARKUP]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `pnotes` (`date`, `body`, `pid`, `user`, `groupname`, `activity`, `authorized`, `title`, `assigned_to`, `message_status`, `update_date`)
                VALUES (NOW(), 'note', ?, 'admin', 'Default', 1, 1, 'Unassigned', 'admin', ?, NOW())",
            [self::PATIENT, self::MARKUP]
        );
        $this->paymentId = (int) QueryUtils::sqlInsert(
            "INSERT INTO `ar_session` (`payer_id`, `user_id`, `reference`, `check_date`, `deposit_date`, `pay_total`, `payment_type`, `description`, `adjustment_code`, `post_to_date`, `patient_id`, `payment_method`)
                VALUES (0, 1, 'stored-text', NOW(), NOW(), 10, ?, 'stored-text', ?, NOW(), ?, ?)",
            [self::MARKUP, self::MARKUP, self::PATIENT, self::MARKUP]
        );

        $this->token = $this->signIn();
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
        if ($this->groupTherapySetting !== null) {
            QueryUtils::sqlStatementThrowException(
                "UPDATE `globals` SET `gl_value` = ? WHERE `gl_name` = 'enable_group_therapy'",
                [$this->groupTherapySetting]
            );
        }
    }

    #[Test]
    public function theNoteStatusIsShownAsText(): void
    {
        $page = $this->page('/interface/patient_file/summary/pnotes_full.php?' . http_build_query([
            'set_pid' => self::PATIENT,
            'csrf_token_form' => $this->token,
        ]));

        $this->assertShownAsText($page, 1);
    }

    #[Test]
    public function theSavedPaymentFieldsAreShownAsText(): void
    {
        $page = $this->page('/interface/billing/new_payment.php?' . QueryString::build(['payment_id' => $this->paymentId]));

        $this->assertShownAsText($page, 3);
    }

    #[Test]
    public function theGroupTabPhoneIsShownAsText(): void
    {
        $setting = QueryUtils::fetchSingleValue("SELECT `gl_value` FROM `globals` WHERE `gl_name` = 'enable_group_therapy'", 'gl_value');
        $this->groupTherapySetting = is_string($setting) ? $setting : '0';
        QueryUtils::sqlStatementThrowException("UPDATE `globals` SET `gl_value` = '1' WHERE `gl_name` = 'enable_group_therapy'");

        $page = $this->page('/interface/main/calendar/add_edit_event.php?' . http_build_query([
            'group' => 'true',
            'patientid' => self::PATIENT,
            'date' => '20261212',
        ]));

        $this->assertShownAsText($page, 1);
    }

    private function assertShownAsText(string $page, int $atLeast): void
    {
        $this->assertStringNotContainsString(self::RAW, $page, 'stored text is not read as markup');
        $this->assertGreaterThanOrEqual($atLeast, substr_count($page, self::SHOWN_AS_TEXT), 'stored text is shown');
    }

    private function page(string $path): string
    {
        return (string) $this->http->get($this->baseUrl . $path)->getBody();
    }

    /**
     * Signs in and returns the session's CSRF token.
     */
    private function signIn(): string
    {
        $this->http->get($this->baseUrl . '/interface/login/login.php?site=default');
        $login = $this->http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => ['authUser' => 'admin', 'clearPass' => 'pass', 'languageChoice' => '1', 'new_login_session_management' => '1'],
        ]);
        $match = u((string) $login->getBody())->match('/var csrf_token_js = "([0-9a-f]+)"/');
        $token = $match[1] ?? null;
        self::assertIsString($token, 'the signed-in main page carries a CSRF token');
        return $token;
    }

    private function removeFixtures(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `ar_session` WHERE `reference` = ?', ['stored-text']);
        QueryUtils::sqlStatementThrowException('DELETE FROM `pnotes` WHERE `pid` = ?', [self::PATIENT]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `patient_data` WHERE `pid` = ?', [self::PATIENT]);
    }
}
