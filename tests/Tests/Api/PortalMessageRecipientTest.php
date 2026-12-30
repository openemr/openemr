<?php

/**
 * A portal patient may send a secure message only to the staff the portal offers, and may reply
 * to staff who have written to them. The tests post to portal/messaging/handle_note.php as a
 * signed-in patient and check what was stored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use Composer\Pcre\Preg;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Tests\Fixtures\PortalPatientFixtureManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class PortalMessageRecipientTest extends TestCase
{
    private const HANDLER = '/portal/messaging/handle_note.php';

    private string $baseUrl = '';
    private Client $http;
    private PortalPatientFixtureManager $fixtures;
    private string $csrfToken = '';
    private string $patient = '';
    private string $otherPatient = '';
    private string $offeredStaff = '';
    private string $otherStaff = '';
    private ?string $portalEnabled = null;

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        $this->http = $this->newBrowser();
        if ($this->http->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The portal message recipient test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }

        $this->fixtures = new PortalPatientFixtureManager();
        $suffix = bin2hex(random_bytes(4));
        $this->patient = 'pmr-patient-' . $suffix;
        $this->otherPatient = 'pmr-other-patient-' . $suffix;
        $this->offeredStaff = 'pmr-offered-' . $suffix;
        $this->otherStaff = 'pmr-other-staff-' . $suffix;

        $this->enablePortal();
        $password = 'PortalMessage-' . $suffix . '!';
        $email = $this->patient . '@test.example';
        $this->fixtures->installPortalPatient($this->patient, $password, $email);
        $this->fixtures->installPortalPatient($this->otherPatient, $password);
        $this->installStaff($this->offeredStaff, 1);
        $this->installStaff($this->otherStaff, 0);
        $this->signIn($password, $email);
    }

    protected function tearDown(): void
    {
        if (!isset($this->fixtures)) {
            return;
        }
        $accounts = [$this->patient, $this->otherPatient, $this->offeredStaff, $this->otherStaff];
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM onsite_mail WHERE owner IN (?, ?, ?, ?) OR recipient_id = ?',
            [...$accounts, $this->patient]
        );
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM users WHERE username IN (?, ?, ?, ?)',
            $accounts
        );
        $this->fixtures->removePortalPatientFixtures();
        $this->restorePortalSetting();
    }

    #[Test]
    #[TestWith(['add'])]
    #[TestWith(['reply'])]
    public function anotherPatientIsRefused(string $task): void
    {
        $this->assertRefused($this->send($task, $this->otherPatient), $this->otherPatient);
    }

    #[Test]
    #[TestWith(['add'])]
    #[TestWith(['reply'])]
    public function anotherPatientWhoAlreadyWroteToThePatientIsRefused(string $task): void
    {
        $this->storeMessageToPatient($this->otherPatient);

        $this->assertRefused($this->send($task, $this->otherPatient), $this->otherPatient);
    }

    #[Test]
    #[TestWith(['add'])]
    #[TestWith(['reply'])]
    public function staffThePortalDoesNotOfferAreRefused(string $task): void
    {
        $this->assertRefused($this->send($task, $this->otherStaff), $this->otherStaff);
    }

    #[Test]
    public function aMissingRecipientIsRefused(): void
    {
        $this->assertRefused($this->send('add', ''), '');
    }

    #[Test]
    #[TestWith(['add'])]
    #[TestWith(['reply'])]
    public function offeredStaffReceiveTheMessage(string $task): void
    {
        $this->assertDelivered($this->send($task, $this->offeredStaff), $this->offeredStaff);
    }

    #[Test]
    public function aReplyReachesStaffWhoWroteToThePatient(): void
    {
        $this->storeMessageToPatient($this->otherStaff);

        $this->assertDelivered($this->send('reply', $this->otherStaff), $this->otherStaff);
    }

    #[Test]
    public function aNewMessageToStaffWhoWroteToThePatientIsRefused(): void
    {
        $this->storeMessageToPatient($this->otherStaff);

        $this->assertRefused($this->send('add', $this->otherStaff), $this->otherStaff);
    }

    #[Test]
    public function aReplyToStaffIsRefusedWhenThePatientSentTheMessageUnderTheirName(): void
    {
        $this->storeMessageToPatient($this->otherStaff, $this->patient);

        $this->assertRefused($this->send('reply', $this->otherStaff), $this->otherStaff);
    }

    #[Test]
    public function aReplyIsRefusedWhenThePatientAndTheStaffMemberShareALogin(): void
    {
        $this->installStaff($this->patient, 0);
        $this->storeMessageToPatient($this->patient);

        $this->assertSame(403, $this->send('reply', $this->patient)->getStatusCode());
        $this->assertSame(1, $this->countMessages($this->patient, $this->patient), 'only the fixture is stored');
    }

    #[Test]
    public function aReplyIsRefusedWhenAnotherPatientAndTheStaffMemberShareALogin(): void
    {
        $this->installStaff($this->otherPatient, 0);
        $this->storeMessageToPatient($this->otherPatient);

        $this->assertRefused($this->send('reply', $this->otherPatient), $this->otherPatient);
    }

    /** The other patient could read it, because mailboxes are found by login. */
    #[Test]
    #[TestWith(['add'])]
    #[TestWith(['reply'])]
    public function offeredStaffWhoShareALoginWithAnotherPatientAreRefused(string $task): void
    {
        $this->installStaff($this->otherPatient, 1);

        $this->assertRefused($this->send($task, $this->otherPatient), $this->otherPatient);
        $this->assertStringNotContainsString($this->otherPatient, $this->messagesPage(), 'nor are they offered');
    }

    #[Test]
    public function aPatientCannotSendAsStaffWhoseLoginIsTheSameNumber(): void
    {
        $number = random_int(100000, 999999);
        $this->patient = $number . '000';
        $staffLogin = $number . 'e3';
        $password = 'PortalMessage-' . $number . '!';
        $email = $this->patient . '@test.example';
        $this->fixtures->installPortalPatient($this->patient, $password, $email);
        $this->http = $this->newBrowser();
        $this->signIn($password, $email);

        $response = $this->send('add', $this->offeredStaff, $staffLogin);

        $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(0, $this->countMessages($this->patient, $staffLogin), 'nothing is stored as sent');
        $this->assertSame(0, $this->countMessages($this->offeredStaff, $staffLogin), 'nothing reaches the recipient');
        $this->assertStringNotContainsString('csrf: "', $this->messagesPage(), 'the patient is signed out');
    }

    #[Test]
    public function theComposePageOffersOnlyPortalStaff(): void
    {
        $page = $this->messagesPage();

        $this->assertStringContainsString($this->offeredStaff, $page);
        $this->assertStringNotContainsString($this->otherStaff, $page);
        $this->assertStringNotContainsString($this->otherPatient, $page);
    }

    #[Test]
    public function staffMayStillWriteToAPatient(): void
    {
        $this->signInAsStaff();

        $response = $this->send('add', $this->patient);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', (string) $response->getBody());
        $this->assertSame(1, $this->countMessages($this->patient, 'admin'));
    }

    #[Test]
    public function staffCannotSendToABlankRecipient(): void
    {
        $this->signInAsStaff();

        $this->assertSame(403, $this->send('add', '', 'admin')->getStatusCode());
        $this->assertSame(0, $this->countTestMessagesFromAdmin(), 'nothing is stored as sent');
    }

    /** The mail writer skips a login of "0", so only the sender's copy could be stored. */
    #[Test]
    public function noSentCopyIsKeptWhenTheRecipientsCopyIsNotStored(): void
    {
        $this->signInAsStaff();

        $this->assertNotSame('ok', (string) $this->send('add', '0', 'admin')->getBody());
        $this->assertSame(0, $this->countTestMessagesFromAdmin(), 'nothing is stored as sent');
    }

    /** Archiving matches a chain number or an id, so a chain must use its message's real id. */
    #[Test]
    public function eachCopyStartsAChainNumberedByItsOwnId(): void
    {
        // Deleting the newest message leaves a gap, so the next id isn't the highest one plus 1.
        $this->storeMessageToPatient($this->offeredStaff);
        QueryUtils::sqlStatementThrowException('DELETE FROM onsite_mail WHERE owner = ?', [$this->patient]);

        $this->assertDelivered($this->send('add', $this->offeredStaff), $this->offeredStaff);

        $sent = $this->fetchChain($this->patient);
        $received = $this->fetchChain($this->offeredStaff);
        $this->assertSame([$sent['id'], $sent['id']], [$sent['mail_chain'], $sent['reply_mail_chain']]);
        $this->assertSame([$received['id'], $sent['id']], [$received['mail_chain'], $received['reply_mail_chain']]);
    }

    private function signInAsStaff(): void
    {
        $this->http = $this->newBrowser();
        $this->http->get($this->baseUrl . '/interface/login/login.php?site=default');
        $this->http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        $this->readCsrfToken();
    }

    private function countTestMessagesFromAdmin(): int
    {
        $count = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT COUNT(*) AS message_count
            FROM onsite_mail
            WHERE
                owner = 'admin'
                AND sender_id = 'admin'
                AND body = 'Portal message recipient test'
            SQL,
            'message_count'
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    /**
     * @return array<mixed>
     */
    private function fetchChain(string $owner): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT id, mail_chain, reply_mail_chain FROM onsite_mail WHERE owner = ?',
            [$owner]
        );
        $this->assertCount(1, $rows);

        return $rows[0];
    }

    private function newBrowser(): Client
    {
        return new Client([
            'verify' => false,
            'http_errors' => false,
            'cookies' => new CookieJar(),
            'allow_redirects' => true,
            'timeout' => 30,
        ]);
    }

    private function assertRefused(ResponseInterface $response, string $recipient): void
    {
        $this->assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(0, $this->countMessages($recipient, $this->patient), 'nothing reaches the recipient');
        $this->assertSame(0, $this->countMessages($this->patient, $this->patient), 'nothing is stored as sent');
    }

    private function assertDelivered(ResponseInterface $response, string $recipient): void
    {
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('ok', (string) $response->getBody());
        $this->assertSame(1, $this->countMessages($recipient, $this->patient), 'the recipient has the message');
        $this->assertSame(1, $this->countMessages($this->patient, $this->patient), 'the patient has a sent copy');
    }

    private function countMessages(string $owner, string $sender): int
    {
        $count = QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS message_count FROM onsite_mail WHERE owner = ? AND sender_id = ?',
            'message_count',
            [$owner, $sender]
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    private function send(string $task, string $recipient, ?string $sender = null): ResponseInterface
    {
        return $this->http->post($this->baseUrl . self::HANDLER, [
            'form_params' => [
                'csrf_token_form' => $this->csrfToken,
                'task' => $task,
                'sender_id' => $sender ?? $this->patient,
                'recipient_id' => $recipient,
                'recipient_name' => 'Fixture Recipient',
                'title' => 'General',
                'inputBody' => 'Portal message recipient test',
            ],
        ]);
    }

    private function storeMessageToPatient(string $sender, ?string $signedInAs = null): void
    {
        QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO onsite_mail (
                date,
                body,
                owner,
                user,
                activity,
                title,
                message_status,
                mail_chain,
                sender_id,
                recipient_id
            )
            VALUES (NOW(), 'Fixture', ?, ?, 1, 'General', 'New', 1, ?, ?)
            SQL,
            [$this->patient, $signedInAs ?? $sender, $sender, $this->patient]
        );
    }

    private function installStaff(string $username, int $portalUser): void
    {
        QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO users (username, fname, lname, active, portal_user)
            VALUES (?, 'Fixture', 'Staff', 1, ?)
            SQL,
            [$username, $portalUser]
        );
    }

    private function signIn(string $password, string $email): void
    {
        $this->http->get($this->baseUrl . '/portal/index.php?site=default');
        $this->http->post($this->baseUrl . '/portal/get_patient_info.php', [
            'form_params' => ['uname' => $this->patient, 'pass' => $password, 'passaddon' => $email],
        ]);
        $this->readCsrfToken();
    }

    private function readCsrfToken(): void
    {
        $this->assertTrue(
            Preg::isMatch('/csrf: "([^"]+)"/', $this->messagesPage(), $match),
            'the messages page opens for the signed-in user'
        );
        $this->csrfToken = $match[1];
    }

    private function messagesPage(): string
    {
        return (string) $this->http->get($this->baseUrl . '/portal/messaging/messages.php')->getBody();
    }

    private function enablePortal(): void
    {
        $value = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT gl_value
            FROM globals
            WHERE gl_name = 'portal_onsite_two_enable' AND gl_index = 0
            SQL,
            'gl_value'
        );
        $this->portalEnabled = is_string($value) ? $value : null;
        $this->savePortalSetting('1');
    }

    private function restorePortalSetting(): void
    {
        if ($this->portalEnabled !== null) {
            $this->savePortalSetting($this->portalEnabled);
            return;
        }
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            DELETE FROM globals
            WHERE gl_name = 'portal_onsite_two_enable' AND gl_index = 0
            SQL
        );
    }

    private function savePortalSetting(string $value): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO globals (gl_name, gl_index, gl_value)
            VALUES ('portal_onsite_two_enable', 0, ?)
            ON DUPLICATE KEY UPDATE gl_value = VALUES (gl_value)
            SQL,
            [$value]
        );
    }
}
