<?php

/**
 * The staff list a portal patient may write to, against the real users table.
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
use OpenEMR\Services\PortalMessagingRecipients;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PortalMessagingRecipientsTest extends TestCase
{
    private PortalMessagingRecipients $recipients;

    /** @var list<mixed> ids of the site's own portal users, turned off during the test */
    private array $sitePortalUsers = [];

    /** @var list<int> */
    private array $installedUsers = [];

    protected function setUp(): void
    {
        $this->recipients = new PortalMessagingRecipients();
        $this->sitePortalUsers = QueryUtils::fetchTableColumn('SELECT id FROM users WHERE portal_user = 1', 'id');
        QueryUtils::sqlStatementThrowException('UPDATE users SET portal_user = 0');
    }

    protected function tearDown(): void
    {
        foreach ($this->installedUsers as $id) {
            QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE id = ?', [$id]);
        }
        foreach ($this->sitePortalUsers as $id) {
            QueryUtils::sqlStatementThrowException('UPDATE users SET portal_user = 1 WHERE id = ?', [$id]);
        }
    }

    #[Test]
    public function onlyActivePortalUsersWithALoginAreOffered(): void
    {
        $this->installUser('phpunit-offered', 1, 1);
        $this->installUser('phpunit-inactive', 0, 1);
        $this->installUser('phpunit-not-portal', 1, 0);
        $this->installUser('', 1, 1);

        $this->assertSame(
            [['userid' => 'phpunit-offered', 'username' => 'Fixture Staff']],
            $this->recipients->offeredStaff()
        );
        $this->assertSame('phpunit-offered', $this->recipients->findForNewMessage('phpunit-offered'));
        $this->assertNull($this->recipients->findForNewMessage('phpunit-inactive'));
        $this->assertNull($this->recipients->findForNewMessage('phpunit-not-portal'));
        $this->assertNull($this->recipients->findForNewMessage(''));
        $this->assertNull($this->recipients->findForReply('', 'phpunit-patient'));
    }

    #[Test]
    public function theFirstUserIsOfferedWhenThereAreNoPortalUsers(): void
    {
        $firstUser = QueryUtils::fetchSingleValue('SELECT username FROM users WHERE id = 1', 'username');
        $this->assertIsString($firstUser);

        $this->assertSame([$firstUser], array_column($this->recipients->offeredStaff(), 'userid'));
        $this->assertSame($firstUser, $this->recipients->findForNewMessage($firstUser));
    }

    private function installUser(string $username, int $active, int $portalUser): void
    {
        $this->installedUsers[] = QueryUtils::sqlInsert(
            "INSERT INTO users (username, fname, lname, active, portal_user) VALUES (?, 'Fixture', 'Staff', ?, ?)",
            [$username, $active, $portalUser]
        );
    }
}
