<?php

/**
 * Storing the two copies of a portal message, against the real onsite_mail table.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Portal;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\PortalMessageDelivery;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class PortalMessageDeliveryTest extends TestCase
{
    private const SENDER = 'phpunit-mail-sender';
    private const RECIPIENT = 'phpunit-mail-recipient';

    protected function setUp(): void
    {
        $this->deleteTestMail();
    }

    protected function tearDown(): void
    {
        $this->deleteTestMail();
    }

    #[Test]
    public function aNewMessagePointsRepliesAtTheSendersCopy(): void
    {
        $this->assertSame(1, $this->send(self::RECIPIENT));

        $sent = $this->fetchCopy(self::SENDER);
        $received = $this->fetchCopy(self::RECIPIENT);
        $this->assertSame([$sent['id'], $sent['id']], [$sent['mail_chain'], $sent['reply_mail_chain']]);
        $this->assertSame([$received['id'], $sent['id']], [$received['mail_chain'], $received['reply_mail_chain']]);
    }

    #[Test]
    public function aReplyJoinsEachUsersOwnChain(): void
    {
        $this->assertSame(1, $this->send(self::RECIPIENT, 41, 40));

        $sent = $this->fetchCopy(self::SENDER);
        $received = $this->fetchCopy(self::RECIPIENT);
        $this->assertEquals([41, 41], [$sent['mail_chain'], $sent['reply_mail_chain']]);
        $this->assertEquals([40, 41], [$received['mail_chain'], $received['reply_mail_chain']]);
    }

    /** The compose page sends no note id when a new message is written with another one open. */
    #[Test]
    public function aNewMessageThatJoinsARecipientsChainStillPointsRepliesAtTheSendersCopy(): void
    {
        $this->assertSame(1, $this->send(self::RECIPIENT, 0, 40));

        $sent = $this->fetchCopy(self::SENDER);
        $received = $this->fetchCopy(self::RECIPIENT);
        $this->assertEquals([$sent['id'], $sent['id']], [$sent['mail_chain'], $sent['reply_mail_chain']]);
        $this->assertEquals([40, $sent['id']], [$received['mail_chain'], $received['reply_mail_chain']]);
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['0'])]
    public function nothingIsStoredWithoutARecipient(string $recipient): void
    {
        $this->assertSame('failed', $this->send($recipient));
        $this->assertSame([], $this->fetchCopies(self::SENDER));
    }

    /**
     * Site code may still call this function.
     *
     * @deprecated The function under test is deprecated. Remove both together.
     */
    #[Test]
    public function sendMailStillStoresOneCopyInItsOwnChain(): void
    {
        require_once __DIR__ . '/../../../../portal/lib/portal_mail.inc.php';

        $this->assertSame(1, sendMail(self::RECIPIENT, 'Fixture', '', '', '0', self::SENDER, 'Sender', self::RECIPIENT, 'Recipient'));
        $this->assertSame('failed', sendMail('', 'Fixture', '', '', '0', self::SENDER, 'Sender', '', ''));

        $received = $this->fetchCopy(self::RECIPIENT);
        $this->assertSame([$received['id'], $received['id']], [$received['mail_chain'], $received['reply_mail_chain']]);
        $this->assertSame([], $this->fetchCopies(self::SENDER));
    }

    #[Test]
    public function theSendersCopyIsNotKeptWhenTheRecipientsCopyFails(): void
    {
        // Only the recipient's copy uses the reply id, so only its insert fails.
        $failsWhenStored = new class implements \Stringable {
            public function __toString(): string
            {
                throw new \RuntimeException('The recipient copy fails');
            }
        };
        try {
            $this->send(self::RECIPIENT, 0, $failsWhenStored);
            self::fail('The failure reaches the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('The recipient copy fails', $e->getMessage());
        }

        $this->assertSame([], $this->fetchCopies(self::SENDER));
    }

    /** The writer's own transaction must not commit its caller's. */
    #[Test]
    public function bothCopiesAreRolledBackWithTheCallersTransaction(): void
    {
        $failure = new \RuntimeException('The caller fails after sending');
        try {
            QueryUtils::inOuterTransaction(function () use ($failure): never {
                $this->send(self::RECIPIENT);
                throw $failure;
            });
        } catch (\RuntimeException $e) {
            $this->assertSame($failure, $e);
        }

        $this->assertSame([], $this->fetchCopies(self::SENDER));
        $this->assertSame([], $this->fetchCopies(self::RECIPIENT));
    }

    private function send(string $recipient, int $noteId = 0, int|\Stringable $replyId = 0): int|string
    {
        return (new PortalMessageDelivery(new Session(new MockArraySessionStorage())))->send(self::SENDER, 'Fixture', 'General', '', $noteId, self::SENDER, 'Sender', $recipient, 'Recipient', 'New', $replyId);
    }

    /**
     * @return array<mixed>
     */
    private function fetchCopy(string $owner): array
    {
        $copies = $this->fetchCopies($owner);
        $this->assertCount(1, $copies);

        return $copies[0];
    }

    /**
     * @return list<array<mixed>>
     */
    private function fetchCopies(string $owner): array
    {
        return QueryUtils::fetchRecords(
            'SELECT id, mail_chain, reply_mail_chain FROM onsite_mail WHERE owner = ?',
            [$owner]
        );
    }

    private function deleteTestMail(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM onsite_mail WHERE sender_id = ?', [self::SENDER]);
    }
}
