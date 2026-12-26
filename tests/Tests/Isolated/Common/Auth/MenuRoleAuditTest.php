<?php

/**
 * A menu role change is an audit sentence. The same role is not.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use OpenEMR\Common\Auth\MenuRoleAudit;
use PHPUnit\Framework\TestCase;

final class MenuRoleAuditTest extends TestCase
{
    public function testAChangeNamesTheOldRoleAndTheNewRole(): void
    {
        $comment = MenuRoleAudit::comment('Main menu role', 'clerk', 'standard', 'answering');

        $this->assertSame('Main menu role for clerk changed from standard to answering', $comment);
    }

    public function testTheSameRoleWritesNothing(): void
    {
        $this->assertNull(MenuRoleAudit::comment('Main menu role', 'clerk', 'standard', 'standard'));
    }

    public function testAValuePastTheColumnIsTheStoredRole(): void
    {
        $long = str_repeat('a', 55);
        $stored = str_repeat('a', MenuRoleAudit::COLUMN_LENGTH);
        $this->assertSame($stored, MenuRoleAudit::stored($long));
        $this->assertNull(MenuRoleAudit::comment('Main menu role', 'clerk', $stored, $long));
        $this->assertSame(
            'Main menu role for clerk changed from standard to ' . $stored,
            MenuRoleAudit::comment('Main menu role', 'clerk', 'standard', $long)
        );
    }
}
